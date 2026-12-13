<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Affiliate;
use App\Models\BranchExpense;
use App\Models\CashDrawerShift;
use App\Services\AuditLogService;
use App\Services\IdempotencyService;
use App\Services\ManagerPinVerificationService;
use App\Services\ShiftEnforcementService;
use App\Services\TimezoneService;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ExpenseController extends Controller
{
    /**
     * Retrieve paginated list of branch operating expenses with date range and summary.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantContext = app(TenantContext::class);
        $businessId = $tenantContext->getBusinessId();
        $isSuperAdmin = $user && $user->isSuperAdmin();

        $member = $tenantContext->getMember() ?? ($businessId && $user ? $user->getBusinessMembership($businessId) : null);
        $isOwner = $member ? $member->isOwner() : ($isSuperAdmin || ($user && $user->isPlatformAdmin()));

        $canAccessConsolidated = $tenantContext->canAccessConsolidated() || $isOwner || $isSuperAdmin;

        $scope = $tenantContext->resolveBranchScope(
            $request,
            $businessId ? (int) $businessId : null,
            $canAccessConsolidated,
            fallbackBranchId: !$businessId ? $user?->affiliate_id : null
        );
        if ($scope['error']) {
            return $scope['error'];
        }

        $targetBranchId = $scope['branch_id'];

        // Date filtering with timezone-awareness
        $startDate = $request->get('start_date');
        $endDate = $request->get('end_date');
        $dateParam = $request->get('date');

        $business = $businessId ? \App\Models\Business::find($businessId) : null;
        $tz = $business?->timezone ?? 'Asia/Jakarta';
        $bounds = TimezoneService::resolveQueryBounds($startDate, $endDate, $dateParam, $tz);

        $query = BranchExpense::with(['branch', 'requestedBy', 'approvedBy', 'voidBy'])
            ->whereBetween(DB::raw('COALESCE(branch_expenses.disbursed_at, branch_expenses.created_at)'), [$bounds['start_utc'], $bounds['end_utc']]);

        if ($businessId) {
            $query->where('business_id', $businessId);
        }
        if ($targetBranchId !== null) {
            $query->where('branch_id', $targetBranchId);
        }

        $summaryQuery = (clone $query)->whereNotIn('status', ['rejected', 'void']);

        $summaryTotals = $summaryQuery
            ->selectRaw(
                "COUNT(*) as total_count,
                 COALESCE(SUM(amount), 0) as total_amount,
                 COALESCE(SUM(CASE WHEN payment_source = 'cash_drawer' AND status IN ('approved', 'disbursed') THEN amount ELSE 0 END), 0) as cash_drawer_amount"
            )
            ->first();

        $totalExpenses = (float) ($summaryTotals->total_amount ?? 0);
        $cashDrawerExpenses = (float) ($summaryTotals->cash_drawer_amount ?? 0);

        $categoryBreakdown = (clone $summaryQuery)
            ->select('category', DB::raw('COUNT(*) as total_count'), DB::raw('SUM(amount) as total_amount'))
            ->groupBy('category')
            ->get()
            ->mapWithKeys(fn ($row) => [
                ($row->category ?? 'other') => [
                    'count' => (int) $row->total_count,
                    'total' => (float) $row->total_amount,
                ],
            ])
            ->all();

        $perPage = max(1, min(50, (int) $request->get('per_page', 50)));
        $expensesPaginator = $query->latest('created_at')->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => [
                'branch_id' => $targetBranchId,
                'is_consolidated' => $targetBranchId === null,
                'start_date' => $bounds['start_date'],
                'end_date' => $bounds['end_date'],
                'date' => $bounds['date_label'],
                'timezone' => $tz,
                'summary' => [
                    'total_expenses' => $totalExpenses,
                    'cash_drawer_expenses' => $cashDrawerExpenses,
                    'count' => (int) ($summaryTotals->total_count ?? 0),
                    'by_category' => empty($categoryBreakdown) ? (object)[] : $categoryBreakdown,
                    'categories' => empty($categoryBreakdown) ? (object)[] : $categoryBreakdown,
                ],
                'pagination' => [
                    'current_page' => $expensesPaginator->currentPage(),
                    'last_page' => $expensesPaginator->lastPage(),
                    'per_page' => $expensesPaginator->perPage(),
                    'total' => $expensesPaginator->total(),
                ],
                'expenses' => $expensesPaginator->getCollection()->map(function ($exp) {
                    $hasValidReceiptPath = is_string($exp->receipt_image_path)
                        && $exp->receipt_image_path !== ''
                        && !str_starts_with($exp->receipt_image_path, 'data:image');
                    return [
                        'id' => $exp->id,
                        'expense_number' => $exp->expense_number,
                        'branch_id' => $exp->branch_id,
                        'branch_name' => $exp->branch?->name ?? 'Cabang',
                        'category' => $exp->category,
                        'title' => $exp->title,
                        'amount' => (float)$exp->amount,
                        'payment_source' => $exp->payment_source,
                        'status' => $exp->status,
                        'requested_by_name' => $exp->requestedBy?->name ?? 'Staff',
                        'approved_by_name' => $exp->approvedBy?->name,
                        'void_by_name' => $exp->voidBy?->name,
                        'void_reason' => $exp->void_reason,
                        'voided_at' => $exp->voided_at?->toIso8601String(),
                        'receipt_image_url' => $hasValidReceiptPath ? url("/api/v1/cashier/expenses/{$exp->id}/receipt-file") : null,
                        'notes' => $exp->notes,
                        'disbursed_at' => $exp->disbursed_at?->toIso8601String(),
                        'created_at' => $exp->created_at?->toIso8601String(),
                    ];
                })->values(),
            ],
        ]);
    }

    /**
     * Record a new branch operating expense.
     * Enforces role authority: Staff > 100k requires Manager PIN.
     */
    public function store(Request $request): JsonResponse
    {
        $receiptRule = $request->hasFile('receipt_image')
            ? ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120']
            : ['nullable', 'string'];

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'amount' => 'required|numeric|min:100',
            'category' => 'required|in:operational,maintenance,supplies,utilities,marketing,other',
            'payment_source' => 'required|in:cash_drawer,bank_transfer,petty_cash',
            'branch_id' => 'nullable|integer',
            'notes' => 'nullable|string',
            'manager_pin' => 'nullable|string',
            'receipt_image' => $receiptRule,
        ]);

        $user = $request->user();
        $tenantContext = app(TenantContext::class);
        $businessId = $tenantContext->getBusinessId();

        $branchId = $validated['branch_id']
            ?? ($request->header('X-Branch-Id') ?: null)
            ?? ($tenantContext->isBranchRestricted() ? $tenantContext->getBranchId() : null);

        if (!$branchId) {
            throw ValidationException::withMessages([
                'branch_id' => ['Cabang/outlet wajib dipilih untuk mencatat pengeluaran cabang.'],
            ]);
        }

        if ($tenantContext->isBranchRestricted() && !$tenantContext->canAccessBranch((int)$branchId)) {
            return response()->json([
                'success' => false,
                'message' => 'Akses cabang ditolak. Anda tidak berwenang mencatat pengeluaran di cabang ini.',
                'code' => 'BRANCH_ACCESS_DENIED',
            ], 403);
        }

        $branch = Affiliate::withoutGlobalScope(\App\Scopes\TenantScope::class)
            ->where('id', (int)$branchId)
            ->when($businessId, fn ($q) => $q->where('business_id', $businessId))
            ->where('is_active', true)
            ->first();
        if (!$branch) {
            throw ValidationException::withMessages([
                'branch_id' => ['Cabang tidak valid untuk bisnis ini.'],
            ]);
        }

        $amount = (float)$validated['amount'];
        $member = $tenantContext->getMember() ?? ($businessId && $user ? $user->getBusinessMembership($businessId) : null);
        $isOwnerOrAdmin = $member ? ($member->isOwner() || $member->role === 'admin') : ($user->isSuperAdmin() || $user->isPlatformAdmin());

        $status = 'approved';
        $approvedBy = null;

        $business = $businessId ? \App\Models\Business::find($businessId) : null;
        $threshold = (float)($branch->expense_pin_threshold_override ?? $business?->expense_pin_threshold ?? 100000.00);

        if ($isOwnerOrAdmin) {
            $approvedBy = $user->id;
        } else {
            // Check dynamic threshold for staff
            $requirePin = ($business?->require_expense_pin ?? true) && ($amount > $threshold);

            if (!$requirePin) {
                $approvedBy = $user->id;
            } else {
                $rawPin = isset($validated['manager_pin']) ? trim((string)$validated['manager_pin']) : null;
                $matchingManager = ManagerPinVerificationService::verify(
                    $user,
                    $rawPin,
                    $businessId ? (int)$businessId : null,
                    (int)$branchId,
                    'Pengeluaran kas cabang di atas Rp ' . number_format($threshold, 0, ',', '.') .
                    ' (Rp ' . number_format($amount, 0, ',', '.') .
                    ') wajib diverifikasi menggunakan PIN Manager Cabang.',
                    $request->ip(),
                    'BranchExpense',
                    true
                );
                $approvedBy = $matchingManager->id;
            }
        }

        return IdempotencyService::execute(
            $request,
            $businessId ? (int) $businessId : (int) $branch->business_id,
            'expense.store',
            function () use ($request, $validated, $user, $businessId, $branch, $business, $amount, $status, $approvedBy): JsonResponse {
                // Handle image upload if provided
                $imagePath = null;
                if ($request->hasFile('receipt_image')) {
                    $imagePath = $request->file('receipt_image')->store('receipt_expenses', 'local');
                } elseif (!empty($validated['receipt_image'])) {
                    $photoData = (string) $validated['receipt_image'];
                    if (!preg_match('/^data:image\/(jpeg|jpg|png|webp);base64,/i', $photoData, $matches)) {
                        throw ValidationException::withMessages([
                            'receipt_image' => ['Format gambar bukti tidak valid. Gunakan JPG, PNG, atau WEBP base64.'],
                        ]);
                    }

                    $decoded = base64_decode(substr($photoData, strpos($photoData, ',') + 1), true);
                    if ($decoded === false || strlen($decoded) > 5 * 1024 * 1024) {
                        throw ValidationException::withMessages([
                            'receipt_image' => ['Gambar bukti tidak valid atau melebihi 5 MB.'],
                        ]);
                    }

                    $ext = strtolower($matches[1]) === 'jpeg' ? 'jpg' : strtolower($matches[1]);
                    $filename = 'exp_' . time() . '_' . Str::random(8) . '.' . $ext;
                    $imagePath = 'receipt_expenses/' . $filename;
                    Storage::disk('local')->put($imagePath, $decoded);
                }

                $datePrefix = TimezoneService::businessDatePrefix($business);
                $expenseNumber = sprintf('EXP-%s-%s-%s', $branch->code ?? 'CBG', $datePrefix, strtoupper(substr((string) Str::ulid(), -8)));

                return DB::transaction(function () use (
                    $validated,
                    $user,
                    $businessId,
                    $branch,
                    $amount,
                    $status,
                    $approvedBy,
                    $imagePath,
                    $expenseNumber
                ): JsonResponse {
                    $shiftId = null;
                    $disbursedAt = null;
                    $finalStatus = $status;
                    if ($validated['payment_source'] === 'cash_drawer') {
                        $activeShift = $this->requireOpenCashDrawerShift(
                            (int)$branch->id,
                            $businessId ? (int)$businessId : (int)$branch->business_id,
                            true
                        );
                        $shiftId = $activeShift->id;
                        if ($finalStatus === 'approved') {
                            $finalStatus = 'disbursed';
                            $disbursedAt = Carbon::now();
                        }
                    }

                    $expense = BranchExpense::create([
                        'business_id' => $businessId ?? $branch->business_id,
                        'branch_id' => $branch->id,
                        'shift_id' => $shiftId,
                        'expense_number' => $expenseNumber,
                        'category' => $validated['category'],
                        'title' => $validated['title'],
                        'amount' => $amount,
                        'payment_source' => $validated['payment_source'],
                        'status' => $finalStatus,
                        'requested_by' => $user->id,
                        'approved_by' => $approvedBy,
                        'disbursed_at' => $disbursedAt,
                        'receipt_image_path' => $imagePath,
                        'notes' => $validated['notes'] ?? null,
                    ]);

                    AuditLogService::log(
                        $user,
                        'branch_expense.created',
                        'BranchExpense',
                        $expense->expense_number,
                        [
                            'title' => $expense->title,
                            'amount' => $expense->amount,
                            'category' => $expense->category,
                            'source' => $expense->payment_source,
                            'status' => $expense->status,
                            'branch' => $branch->name,
                        ]
                    );

                    return response()->json([
                        'success' => true,
                        'message' => 'Pengeluaran cabang berhasil dicatat.',
                        'data' => [
                            'id' => $expense->id,
                            'shift_id' => $expense->shift_id,
                            'expense_number' => $expense->expense_number,
                            'amount' => (float)$expense->amount,
                            'status' => $expense->status,
                            'payment_source' => $expense->payment_source,
                            'disbursed_at' => $expense->disbursed_at?->toIso8601String(),
                        ],
                    ], 201);
                });
            }
        );
    }

    /**
     * Ensure an open CashDrawerShift exists before binding a cash_drawer expense.
     */
    protected function requireOpenCashDrawerShift(int $branchId, ?int $businessId = null, bool $lock = false): CashDrawerShift
    {
        $query = CashDrawerShift::where('branch_id', $branchId)
            ->where('status', 'open')
            ->when($businessId, fn ($q) => $q->where('business_id', $businessId))
            ->latest('opened_at');

        if ($lock) {
            $query->lockForUpdate();
        }

        $activeShift = $query->first();

        if (!$activeShift) {
            throw ValidationException::withMessages([
                'shift' => ['Buka shift kasir terlebih dahulu untuk pengeluaran dari laci tunai.'],
                'cash_shift' => ['Buka shift kasir terlebih dahulu untuk pengeluaran dari laci tunai.'],
                'code' => ['SHIFT_NOT_ACTIVE'],
            ])->status(422);
        }

        return $activeShift;
    }

    /**
     * Approve pending branch expense.
     */
    public function approve(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $tenantContext = app(TenantContext::class);
        $expense = BranchExpense::findOrFail($id);

        if (!in_array($expense->status, ['pending', 'pending_approval'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya pengeluaran berstatus pending yang dapat disetujui.',
                'code' => 'EXPENSE_INVALID_STATUS',
            ], 422);
        }

        if ($tenantContext->isBranchRestricted() && !$tenantContext->canAccessBranch((int)$expense->branch_id)) {
            return response()->json([
                'success' => false,
                'message' => 'Akses cabang ditolak. Anda tidak berwenang menyetujui pengeluaran cabang lain.',
                'code' => 'BRANCH_ACCESS_DENIED',
            ], 403);
        }

        $member = $tenantContext->getMember() ?? $user->getBusinessMembership($expense->business_id);
        $isOwnerOrAdmin = $member ? ($member->isOwner() || $member->role === 'admin') : ($user->isSuperAdmin() || $user->isPlatformAdmin());

        if (!$isOwnerOrAdmin) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Manager atau Owner yang berwenang menyetujui pengeluaran cabang.',
            ], 403);
        }

        $shiftId = $expense->shift_id;
        if ($expense->payment_source === 'cash_drawer' && !$shiftId) {
            $activeShift = $this->requireOpenCashDrawerShift(
                (int)$expense->branch_id,
                $expense->business_id ? (int)$expense->business_id : null
            );
            $shiftId = $activeShift->id;
        }

        $newStatus = ($expense->payment_source === 'cash_drawer') ? 'disbursed' : 'approved';
        $disbursedAt = ($newStatus === 'disbursed') ? Carbon::now() : $expense->disbursed_at;

        $expense->update([
            'shift_id' => $shiftId,
            'status' => $newStatus,
            'approved_by' => $user->id,
            'disbursed_at' => $disbursedAt,
        ]);

        AuditLogService::log(
            $user,
            'branch_expense.approved',
            'BranchExpense',
            $expense->expense_number,
            ['approved_by' => $user->name, 'new_status' => $newStatus]
        );

        return response()->json([
            'success' => true,
            'message' => 'Pengeluaran cabang berhasil disetujui.',
            'data' => $expense,
        ]);
    }

    /**
     * Void a branch expense.
     * Enforces authority (Manager PIN or Owner/Admin role), marks status void,
     * records void metadata, and writes security audit log.
     */
    public function voidExpense(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'reason' => 'required|string|min:5|max:255',
            'manager_pin' => 'nullable|string',
        ]);

        $user = $request->user();
        $tenantContext = app(TenantContext::class);
        $businessId = $tenantContext->getBusinessId() ?? $user->current_business_id ?? $user->business_id;

        $expense = BranchExpense::where('id', $id)
            ->where(function ($q) use ($businessId) {
                if ($businessId) {
                    $q->where('business_id', $businessId);
                }
            })
            ->firstOrFail();

        if ($tenantContext->isBranchRestricted() && !$tenantContext->canAccessBranch((int)$expense->branch_id)) {
            return response()->json([
                'success' => false,
                'message' => 'Akses cabang ditolak. Anda tidak berwenang membatalkan pengeluaran cabang lain.',
                'code' => 'BRANCH_ACCESS_DENIED',
            ], 403);
        }

        if ($expense->status === 'void') {
            return response()->json([
                'success' => false,
                'message' => 'Pengeluaran ini sudah dibatalkan (void) sebelumnya.',
            ], 422);
        }

        $member = $tenantContext->getMember() ?? ($businessId && $user ? $user->getBusinessMembership($businessId) : null);
        $isOwnerOrAdmin = $member ? ($member->isOwner() || $member->role === 'admin') : ($user->isSuperAdmin() || $user->isPlatformAdmin());

        $voidedByUserId = $user->id;

        if (!$isOwnerOrAdmin) {
            $branchId = $expense->branch_id ?? $user->affiliate_id;
            $matchingManager = ManagerPinVerificationService::verify(
                $user,
                $request->manager_pin,
                $businessId ? (int)$businessId : null,
                $branchId ? (int)$branchId : null,
                'Pembatalan pengeluaran kas wajib disetujui menggunakan PIN Manager Cabang.',
                $request->ip(),
                'BranchExpense'
            );
            $voidedByUserId = $matchingManager->id;
        }

        $expense->update([
            'status' => 'void',
            'void_reason' => $request->reason,
            'void_by' => $voidedByUserId,
            'voided_at' => Carbon::now(),
        ]);

        AuditLogService::log(
            $user,
            'branch_expense.voided',
            'BranchExpense',
            $expense->expense_number,
            [
                'reason' => $request->reason,
                'amount' => (float)$expense->amount,
                'void_by' => $voidedByUserId,
            ],
            null,
            request()?->ip(),
            $expense->branch_id
        );

        return response()->json([
            'success' => true,
            'message' => 'Pengeluaran ' . $expense->expense_number . ' berhasil dibatalkan (void).',
            'data' => $expense->fresh(['requestedBy', 'approvedBy', 'voidBy']),
        ]);
    }

    /**
     * Retrieve expense receipt photo document securely under tenant authorization.
     */
    public function getReceiptFile(Request $request, int $id): \Symfony\Component\HttpFoundation\Response
    {
        $tenantContext = app(TenantContext::class);
        $expense = BranchExpense::findOrFail($id);

        if ($tenantContext->isBranchRestricted() && !$tenantContext->canAccessBranch((int)$expense->branch_id)) {
            return response()->json([
                'success' => false,
                'message' => 'Akses cabang ditolak.',
                'code' => 'BRANCH_ACCESS_DENIED',
            ], 403);
        }
        if (empty($expense->receipt_image_path)) {
            return response()->json([
                'success' => false,
                'message' => 'Foto bukti pengeluaran tidak ditemukan.',
            ], 404);
        }

        $disk = 'local';
        if (!Storage::disk($disk)->exists($expense->receipt_image_path)) {
            return response()->json([
                'success' => false,
                'message' => 'File bukti fisik tidak ditemukan pada server.',
            ], 404);
        }

        return Storage::disk($disk)->response($expense->receipt_image_path);
    }
}
