<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\Booking;
use App\Models\Business;
use App\Models\InventoryTransfer;
use App\Models\StaffResignationRequest;
use App\Models\TenantNotification;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class NotificationService
{
    /**
     * Dispatch a notification to a specific user within a business.
     */
    public function notify(
        int $businessId,
        ?int $affiliateId,
        string $userId,
        string $category,
        string $type,
        string $title,
        string $body,
        ?string $actionRoute = null,
        ?array $actionPayload = null,
        ?string $dedupKey = null
    ): ?TenantNotification {
        try {
            if ($dedupKey) {
                return TenantNotification::firstOrCreate(
                    ['dedup_key' => $dedupKey],
                    [
                        'business_id' => $businessId,
                        'affiliate_id' => $affiliateId,
                        'user_id' => $userId,
                        'category' => $category,
                        'type' => $type,
                        'title' => $title,
                        'body' => $body,
                        'action_route' => $actionRoute,
                        'action_payload' => $actionPayload,
                    ]
                );
            }

            return TenantNotification::create([
                'business_id' => $businessId,
                'affiliate_id' => $affiliateId,
                'user_id' => $userId,
                'category' => $category,
                'type' => $type,
                'title' => $title,
                'body' => $body,
                'action_route' => $actionRoute,
                'action_payload' => $actionPayload,
                'dedup_key' => null,
            ]);
        } catch (\Throwable $e) {
            Log::error('Failed to dispatch tenant notification: ' . $e->getMessage(), [
                'business_id' => $businessId,
                'user_id' => $userId,
                'type' => $type,
            ]);
            return null;
        }
    }

    /**
     * Notify multiple users.
     */
    public function notifyUsers(
        int $businessId,
        ?int $affiliateId,
        array $userIds,
        string $category,
        string $type,
        string $title,
        string $body,
        ?string $actionRoute = null,
        ?array $actionPayload = null,
        ?string $dedupKeyPrefix = null
    ): array {
        $notifications = [];
        $uniqueUserIds = array_unique(array_filter($userIds));

        foreach ($uniqueUserIds as $userId) {
            $dedupKey = $dedupKeyPrefix ? "{$dedupKeyPrefix}:{$userId}" : null;
            $notif = $this->notify(
                $businessId,
                $affiliateId,
                $userId,
                $category,
                $type,
                $title,
                $body,
                $actionRoute,
                $actionPayload,
                $dedupKey
            );
            if ($notif) {
                $notifications[] = $notif;
            }
        }

        return $notifications;
    }

    /**
     * Triggered when a staff member submits a transfer request for owner approval.
     */
    public function notifyTransferRequested(InventoryTransfer $transfer): ?TenantNotification
    {
        $business = Business::find($transfer->business_id);
        if (!$business || !$business->owner_id) {
            return null;
        }

        $senderName = $transfer->sender?->name ?? 'Staf';
        $assetName = $transfer->asset?->model?->name ?? $transfer->asset?->asset_code ?? 'Unit';
        $toBranch = $transfer->toAffiliate?->name ?? 'Cabang Tujuan';

        return $this->notify(
            $transfer->business_id,
            $transfer->from_affiliate_id,
            $business->owner_id,
            'transfer',
            'transfer.requested',
            'Pengajuan Mutasi Unit',
            "{$senderName} mengajukan mutasi {$assetName} ({$transfer->transfer_code}) menuju {$toBranch}. Menunggu persetujuan Anda.",
            '/transfers',
            [
                'transfer_id' => $transfer->id,
                'transfer_code' => $transfer->transfer_code,
                'action' => 'review',
            ],
            "transfer.requested:{$transfer->id}"
        );
    }

    /**
     * Triggered when owner approves transfer (now in transit).
     */
    public function notifyTransferApproved(InventoryTransfer $transfer): array
    {
        $assetName = $transfer->asset?->model?->name ?? $transfer->asset?->asset_code ?? 'Unit';
        $notifications = [];

        // 1. Notify destination recipient that unit is coming
        if ($transfer->recipient_id) {
            $notifRecipient = $this->notify(
                $transfer->business_id,
                $transfer->to_affiliate_id,
                $transfer->recipient_id,
                'transfer',
                'transfer.approved',
                'Unit Mutasi Dalam Pengiriman',
                "Unit {$assetName} ({$transfer->transfer_code}) telah disetujui Owner dan sedang dikirim ke cabang Anda. Harap konfirmasi penerimaan saat unit tiba.",
                '/transfers',
                [
                    'transfer_id' => $transfer->id,
                    'transfer_code' => $transfer->transfer_code,
                    'action' => 'receive',
                ],
                "transfer.in_transit:{$transfer->id}:{$transfer->recipient_id}"
            );
            if ($notifRecipient) {
                $notifications[] = $notifRecipient;
            }
        }

        // 2. Notify origin sender that request was approved
        if ($transfer->sent_by && $transfer->sent_by !== $transfer->recipient_id) {
            $notifSender = $this->notify(
                $transfer->business_id,
                $transfer->from_affiliate_id,
                $transfer->sent_by,
                'transfer',
                'transfer.approved',
                'Mutasi Disetujui Owner',
                "Pengajuan mutasi {$transfer->transfer_code} ({$assetName}) telah disetujui oleh Owner dan kini berstatus Dalam Pengiriman.",
                '/transfers',
                [
                    'transfer_id' => $transfer->id,
                    'transfer_code' => $transfer->transfer_code,
                ],
                "transfer.approved_sender:{$transfer->id}:{$transfer->sent_by}"
            );
            if ($notifSender) {
                $notifications[] = $notifSender;
            }
        }

        return $notifications;
    }

    /**
     * Triggered when owner rejects transfer.
     */
    public function notifyTransferRejected(InventoryTransfer $transfer, string $reason): ?TenantNotification
    {
        if (!$transfer->sent_by) {
            return null;
        }

        $assetName = $transfer->asset?->model?->name ?? $transfer->asset?->asset_code ?? 'Unit';

        return $this->notify(
            $transfer->business_id,
            $transfer->from_affiliate_id,
            $transfer->sent_by,
            'transfer',
            'transfer.rejected',
            'Pengajuan Mutasi Ditolak',
            "Pengajuan mutasi {$transfer->transfer_code} ({$assetName}) ditolak oleh Owner. Alasan: {$reason}. Status unit telah dikembalikan ke Siap Sewa.",
            '/transfers',
            [
                'transfer_id' => $transfer->id,
                'transfer_code' => $transfer->transfer_code,
            ],
            "transfer.rejected:{$transfer->id}"
        );
    }

    /**
     * Triggered when recipient confirms unit receipt.
     */
    public function notifyTransferReceived(InventoryTransfer $transfer): array
    {
        $notifications = [];
        $assetName = $transfer->asset?->model?->name ?? $transfer->asset?->asset_code ?? 'Unit';
        $receiverName = $transfer->receiver?->name ?? 'Staf Cabang Tujuan';
        $toBranchName = $transfer->toAffiliate?->name ?? 'cabang tujuan';

        // 1. Notify sender
        if ($transfer->sent_by && $transfer->sent_by !== $transfer->received_by) {
            $notifSender = $this->notify(
                $transfer->business_id,
                $transfer->from_affiliate_id,
                $transfer->sent_by,
                'transfer',
                'transfer.received',
                'Unit Mutasi Berhasil Diterima',
                "Unit {$assetName} ({$transfer->transfer_code}) telah berhasil diterima oleh {$receiverName} di {$toBranchName}.",
                '/transfers',
                [
                    'transfer_id' => $transfer->id,
                    'transfer_code' => $transfer->transfer_code,
                ],
                "transfer.received:{$transfer->id}:{$transfer->sent_by}"
            );
            if ($notifSender) {
                $notifications[] = $notifSender;
            }
        }

        // 2. Notify Owner
        $business = Business::find($transfer->business_id);
        if ($business && $business->owner_id && $business->owner_id !== $transfer->received_by) {
            $notifOwner = $this->notify(
                $transfer->business_id,
                $transfer->to_affiliate_id,
                $business->owner_id,
                'transfer',
                'transfer.received',
                'Mutasi Unit Selesai',
                "Mutasi {$transfer->transfer_code} ({$assetName}) telah selesai dan diterima di {$toBranchName}.",
                '/transfers',
                [
                    'transfer_id' => $transfer->id,
                    'transfer_code' => $transfer->transfer_code,
                ],
                "transfer.received_owner:{$transfer->id}"
            );
            if ($notifOwner) {
                $notifications[] = $notifOwner;
            }
        }

        return $notifications;
    }

    /**
     * Triggered when transfer is cancelled.
     */
    public function notifyTransferCancelled(InventoryTransfer $transfer, User $canceller): array
    {
        $notifications = [];
        $assetName = $transfer->asset?->model?->name ?? $transfer->asset?->asset_code ?? 'Unit';

        // Notify recipient if designated
        if ($transfer->recipient_id && $transfer->recipient_id !== $canceller->id) {
            $notifRecipient = $this->notify(
                $transfer->business_id,
                $transfer->to_affiliate_id,
                $transfer->recipient_id,
                'transfer',
                'transfer.cancelled',
                'Mutasi Unit Dibatalkan',
                "Mutasi unit {$assetName} ({$transfer->transfer_code}) telah dibatalkan oleh {$canceller->name}.",
                '/transfers',
                ['transfer_id' => $transfer->id],
                "transfer.cancelled:{$transfer->id}:{$transfer->recipient_id}"
            );
            if ($notifRecipient) {
                $notifications[] = $notifRecipient;
            }
        }

        // Notify sender if not canceller
        if ($transfer->sent_by && $transfer->sent_by !== $canceller->id) {
            $notifSender = $this->notify(
                $transfer->business_id,
                $transfer->from_affiliate_id,
                $transfer->sent_by,
                'transfer',
                'transfer.cancelled',
                'Mutasi Unit Dibatalkan',
                "Pengajuan mutasi {$transfer->transfer_code} ({$assetName}) telah dibatalkan oleh {$canceller->name}.",
                '/transfers',
                ['transfer_id' => $transfer->id],
                "transfer.cancelled:{$transfer->id}:{$transfer->sent_by}"
            );
            if ($notifSender) {
                $notifications[] = $notifSender;
            }
        }

        return $notifications;
    }

    /**
     * Triggered when a staff member submits a resignation request.
     * Notifies every active Owner of the exact same business_id.
     */
    public function notifyResignationSubmitted(StaffResignationRequest $resignation): ?TenantNotification
    {
        $business = Business::find($resignation->business_id);
        if (!$business) {
            return null;
        }

        $resignation->loadMissing(['user.affiliate', 'businessMember.branchMembers.branch']);
        $staffName = $resignation->user?->name ?? 'Staf';
        $roleRaw = strtolower((string) ($resignation->businessMember?->role ?? $resignation->user?->role ?? 'staff'));
        $roleLabel = match ($roleRaw) {
            'admin' => 'Admin',
            'cashier' => 'Kasir',
            default => 'Staf',
        };
        $branchModels = $resignation->businessMember?->branchMembers
            ?->pluck('branch')
            ->filter()
            ->values();
        $branchName = ($branchModels && $branchModels->isNotEmpty())
            ? $branchModels->pluck('name')->implode(', ')
            : ($resignation->user?->affiliate?->name ?? 'Semua Cabang');
        $affiliateId = $branchModels?->first()?->id ?? $resignation->user?->affiliate_id;
        $reasonSnippet = $resignation->reason ? " Alasan: {$resignation->reason}" : '';

        $ownerUserIds = \App\Models\BusinessMember::where('business_id', $resignation->business_id)
            ->where('is_active', true)
            ->where('role', 'owner')
            ->pluck('user_id')
            ->all();

        if ($business->owner_id) {
            $ownerUserIds[] = $business->owner_id;
        }

        $recipientIds = array_values(array_unique(array_filter(
            $ownerUserIds,
            fn ($uid) => (string) $uid !== (string) $resignation->user_id
        )));

        if (empty($recipientIds)) {
            return null;
        }

        $notifications = $this->notifyUsers(
            $resignation->business_id,
            $affiliateId ? (int) $affiliateId : null,
            $recipientIds,
            'membership',
            'staff.resignation_submitted',
            'Pengajuan Resign Staf',
            "{$staffName} ({$roleLabel} • {$branchName}) mengajukan pengunduran diri dari {$business->name}.{$reasonSnippet}",
            '/organization',
            [
                'resignation_id' => $resignation->id,
                'resignation_request_id' => $resignation->id,
                'business_id' => $resignation->business_id,
                'business_name' => $business->name,
                'member_id' => $resignation->business_member_id,
                'staff_id' => $resignation->user_id,
                'staff_user_id' => $resignation->user_id,
                'staff_name' => $staffName,
                'staff_role' => $roleLabel,
                'branch_name' => $branchName,
                'reason' => $resignation->reason,
                'status' => 'pending',
                'action' => 'review_resignation',
                'target_route' => 'manage_team',
            ],
            "resignation.submitted:{$resignation->id}"
        );

        return $notifications[0] ?? null;
    }

    /**
     * Update owner's resignation notification payload status and mark read once reviewed.
     */
    public function markResignationNotificationDecided(StaffResignationRequest $resignation): void
    {
        $resignationId = (int) $resignation->id;

        $notifications = TenantNotification::withoutGlobalScopes()
            ->where('business_id', $resignation->business_id)
            ->whereIn('type', ['staff.resignation_submitted', 'resignation_request', 'resign_requested'])
            ->where(function ($q) use ($resignationId) {
                $q->where('dedup_key', "resignation.submitted:{$resignationId}")
                  ->orWhereJsonContains('action_payload->resignation_request_id', $resignationId)
                  ->orWhereJsonContains('action_payload->resignation_id', $resignationId);
            })
            ->get();

        foreach ($notifications as $notification) {
            $payload = is_array($notification->action_payload) ? $notification->action_payload : [];
            $payload['status'] = $resignation->status;
            $payload['decision_notes'] = $resignation->decision_notes;
            $payload['rejection_reason'] = $resignation->decision_notes;

            $notification->update([
                'action_payload' => $payload,
                'read_at' => $notification->read_at ?? Carbon::now(),
            ]);
        }
    }

    /**
     * Triggered when owner approves or rejects a resignation request.
     */
    public function notifyResignationDecided(StaffResignationRequest $resignation): ?TenantNotification
    {
        $resignation->loadMissing(['business', 'decidedBy']);
        $isApproved = $resignation->status === 'approved';
        $businessName = $resignation->business?->name ?? 'bisnis rental';
        $ownerName = $resignation->decidedBy?->name ?? 'Owner';
        $title = $isApproved ? 'Pengajuan Resign Disetujui' : 'Pengajuan Resign Ditolak';
        $notesText = $resignation->decision_notes ? " Catatan: {$resignation->decision_notes}" : '';
        $body = $isApproved
            ? "Pengajuan resign Anda dari {$businessName} telah disetujui oleh {$ownerName}.{$notesText}"
            : "Pengajuan resign Anda di {$businessName} ditolak oleh {$ownerName}.{$notesText}";

        return $this->notify(
            $resignation->business_id,
            null,
            $resignation->user_id,
            'membership',
            $isApproved ? 'staff.resignation_approved' : 'staff.resignation_rejected',
            $title,
            $body,
            '/profile',
            [
                'resignation_id' => $resignation->id,
                'resignation_request_id' => $resignation->id,
                'business_id' => $resignation->business_id,
                'business_name' => $businessName,
                'owner_name' => $ownerName,
                'status' => $resignation->status,
                'decision_notes' => $resignation->decision_notes,
                'rejection_reason' => $resignation->decision_notes,
                'target_route' => 'user_profile',
            ],
            "resignation.decided:{$resignation->id}:{$resignation->status}"
        );
    }

    /**
     * Triggered when a rental booking exceeds its scheduled return time plus grace period.
     */
    public function notifyRentalOverdue(Booking $booking, int $overdueHours): array
    {
        $notifications = [];
        $business = Business::find($booking->business_id);
        if (!$business) {
            return [];
        }

        $customerName = $booking->customer?->name ?? 'Pelanggan';
        $customerPhone = $booking->customer?->phone ?? '-';
        $todayDate = Carbon::now($business->timezone ?: 'Asia/Jakarta')->toDateString();
        $dedupPrefix = "rental.overdue:{$booking->id}:{$todayDate}";

        $title = "Unit Sewa Overdue ({$overdueHours} Jam)";
        $body = "Booking {$booking->booking_code} oleh {$customerName} ({$customerPhone}) telah melewati jadwal kembali selama {$overdueHours} jam. Segera hubungi pelanggan untuk proses pengembalian atau perpanjangan sewa.";

        $actionPayload = [
            'booking_id' => $booking->id,
            'booking_code' => $booking->booking_code,
            'customer_name' => $customerName,
            'customer_phone' => $customerPhone,
            'overdue_hours' => $overdueHours,
        ];

        // 1. Notify Owner
        if ($business->owner_id) {
            $notifOwner = $this->notify(
                $booking->business_id,
                $booking->affiliate_id,
                $business->owner_id,
                'rental',
                'rental.overdue',
                $title,
                $body,
                '/bookings',
                $actionPayload,
                "{$dedupPrefix}:{$business->owner_id}"
            );
            if ($notifOwner) {
                $notifications[] = $notifOwner;
            }
        }

        // 2. Notify assigned branch staff / creator
        if ($booking->created_by && $booking->created_by !== $business->owner_id) {
            $notifCreator = $this->notify(
                $booking->business_id,
                $booking->affiliate_id,
                $booking->created_by,
                'rental',
                'rental.overdue',
                $title,
                $body,
                '/bookings',
                $actionPayload,
                "{$dedupPrefix}:{$booking->created_by}"
            );
            if ($notifCreator) {
                $notifications[] = $notifCreator;
            }
        }

        return $notifications;
    }

    /**
     * Triggered when a branch's ready inventory drops to zero or critically low.
     */
    public function notifyLowFleetStock(\App\Models\Affiliate $branch, int $readyCount): array
    {
        $business = Business::find($branch->business_id);
        if (!$business || !$business->owner_id) {
            return [];
        }

        $todayDate = Carbon::now($business->timezone ?: 'Asia/Jakarta')->toDateString();
        $dedupKey = "inventory.low_stock:{$branch->id}:{$todayDate}:{$business->owner_id}";

        $title = "Stok Siap Sewa Menipis ({$branch->name})";
        $body = "Cabang {$branch->name} ({$branch->code}) saat ini hanya memiliki {$readyCount} unit siap sewa. Pertimbangkan mutasi unit dari cabang lain untuk memenuhi permintaan sewa.";

        $notif = $this->notify(
            $branch->business_id,
            $branch->id,
            $business->owner_id,
            'system',
            'inventory.low_stock',
            $title,
            $body,
            '/inventory',
            ['branch_id' => $branch->id, 'ready_count' => $readyCount],
            $dedupKey
        );

        return $notif ? [$notif] : [];
    }

    /**
     * Collect branch staff, booking creator, and business owner IDs for branch-scoped booking alerts.
     */
    protected function getBookingNotificationRecipientIds(Booking $booking, Business $business): array
    {
        $recipientIds = [];

        if ($business->owner_id) {
            $recipientIds[] = $business->owner_id;
        }
        if ($booking->created_by) {
            $recipientIds[] = $booking->created_by;
        }

        if ($booking->affiliate_id) {
            $branchUserIds = User::where('affiliate_id', $booking->affiliate_id)
                ->where('is_active', true)
                ->pluck('id')
                ->all();
            $recipientIds = array_merge($recipientIds, $branchUserIds);

            $memberUserIds = \App\Models\BusinessMember::where('business_id', $booking->business_id)
                ->where('is_active', true)
                ->whereHas('branchMembers', fn ($q) => $q->where('affiliate_id', $booking->affiliate_id))
                ->pluck('user_id')
                ->all();
            $recipientIds = array_merge($recipientIds, $memberUserIds);
        }

        return array_values(array_unique(array_filter($recipientIds)));
    }

    /**
     * Phase 4.1: Grace Period Warning (15 mins before grace_expires_at).
     */
    public function notifyBookingGraceWarning(Booking $booking): array
    {
        $business = Business::find($booking->business_id);
        if (!$business) {
            return [];
        }

        $recipientIds = $this->getBookingNotificationRecipientIds($booking, $business);
        if (empty($recipientIds)) {
            return [];
        }

        $customerName = $booking->customer?->name ?? 'Pelanggan';
        $modelName = $booking->assetModel?->name
            ?? $booking->active_asset?->model?->name
            ?? 'Unit Sewa';
        $tz = $business->timezone ?: 'Asia/Jakarta';
        $graceAt = $booking->grace_expires_at ? Carbon::parse($booking->grace_expires_at) : Carbon::now();
        $minsLeft = max(1, (int) Carbon::now()->diffInMinutes($graceAt, false));
        $graceTimeLabel = $graceAt->copy()->setTimezone($tz)->format('H:i');

        $title = "Batas Ambil Segera Habis ({$booking->booking_code})";
        $body = "Booking {$booking->booking_code} oleh {$customerName} ({$modelName}) belum diambil. Masa tenggang berakhir dalam {$minsLeft} menit ({$graceTimeLabel}).";

        $payload = [
            'booking_id' => $booking->id,
            'booking_code' => $booking->booking_code,
            'customer_name' => $customerName,
            'grace_expires_at' => $graceAt->toIso8601String(),
            'minutes_remaining' => $minsLeft,
        ];

        $dedupPrefix = "booking.grace_warning:{$booking->id}:{$graceAt->timestamp}";

        return $this->notifyUsers(
            $booking->business_id,
            $booking->affiliate_id,
            $recipientIds,
            'rental',
            'booking.grace_warning',
            $title,
            $body,
            '/bookings',
            $payload,
            $dedupPrefix
        );
    }

    /**
     * Phase 4.2: Auto No-Show Executed notification.
     */
    public function notifyBookingAutoNoShow(Booking $booking): array
    {
        $business = Business::find($booking->business_id);
        if (!$business) {
            return [];
        }

        $recipientIds = $this->getBookingNotificationRecipientIds($booking, $business);
        if (empty($recipientIds)) {
            return [];
        }

        $customerName = $booking->customer?->name ?? 'Pelanggan';
        $modelName = $booking->assetModel?->name
            ?? $booking->active_asset?->model?->name
            ?? 'Unit Sewa';
        $forfeited = (float) ($booking->forfeited_dp_amount ?? 0);
        $forfeitedNote = $forfeited > 0
            ? ' DP hangus: Rp ' . number_format($forfeited, 0, ',', '.') . '.'
            : '';

        $title = "Booking Otomatis No-Show ({$booking->booking_code})";
        $body = "Booking {$booking->booking_code} oleh {$customerName} ({$modelName}) melewati masa tenggang ambil dan otomatis ditandai No-Show. Slot unit telah dilepas kembali ke inventaris.{$forfeitedNote}";

        $payload = [
            'booking_id' => $booking->id,
            'booking_code' => $booking->booking_code,
            'customer_name' => $customerName,
            'no_show_at' => $booking->no_show_at?->toIso8601String(),
            'forfeited_dp_amount' => $forfeited,
        ];

        $dedupPrefix = "booking.auto_noshow:{$booking->id}";

        return $this->notifyUsers(
            $booking->business_id,
            $booking->affiliate_id,
            $recipientIds,
            'rental',
            'booking.auto_noshow',
            $title,
            $body,
            '/bookings',
            $payload,
            $dedupPrefix
        );
    }

    /**
     * Triggered when a non-owner branch member submits a bulk import of physical units
     * under `require_owner_approval` policy. Sends a single summary notification to Owners.
     */
    public function notifyBulkUnitApprovalRequested(
        int $businessId,
        ?int $affiliateId,
        User $staff,
        int $unitsCount,
        int $modelsCount,
        array $sampleAssetCodes = [],
        ?int $primaryAssetId = null
    ): array {
        $business = Business::find($businessId);
        if (!$business) {
            return [];
        }

        $branch = $affiliateId
            ? \App\Models\Affiliate::withoutGlobalScopes()->find($affiliateId)
            : null;
        $staffName = $staff->name ?? 'Staf';
        $branchName = $branch?->name ?? 'Cabang';
        $codesPreview = !empty($sampleAssetCodes)
            ? ' (' . implode(', ', array_slice($sampleAssetCodes, 0, 3)) . ($unitsCount > 3 ? ', ...' : '') . ')'
            : '';

        $ownerUserIds = \App\Models\BusinessMember::where('business_id', $businessId)
            ->where('is_active', true)
            ->where('role', 'owner')
            ->pluck('user_id')
            ->all();

        if ($business->owner_id) {
            $ownerUserIds[] = $business->owner_id;
        }

        $recipientIds = array_values(array_unique(array_filter(
            $ownerUserIds,
            fn ($uid) => (string) $uid !== (string) $staff->id
        )));

        if (empty($recipientIds)) {
            return [];
        }

        return $this->notifyUsers(
            $businessId,
            $affiliateId,
            $recipientIds,
            'inventory',
            'unit_approval_requested',
            'Pengajuan Impor Unit Cabang',
            "{$staffName} di cabang {$branchName} mengajukan impor {$unitsCount} unit baru{$codesPreview} dan menunggu persetujuan Owner.",
            '/inventory',
            [
                'business_id' => $businessId,
                'asset_id' => $primaryAssetId,
                'branch_id' => $affiliateId,
                'branch_name' => $branchName,
                'units_count' => $unitsCount,
                'models_count' => $modelsCount,
                'asset_codes' => array_slice($sampleAssetCodes, 0, 10),
                'staff_id' => $staff->id,
                'staff_name' => $staffName,
                'status' => 'pending_approval',
                'is_bulk' => true,
                'target_route' => 'inventory',
            ]
        );
    }

    /**
     * Triggered when a non-owner branch member submits a new physical unit
     * under `require_owner_approval` policy. Notifies all active Owners of the business.
     */
    public function notifyUnitApprovalRequested(Asset $asset, User $staff): array
    {
        $business = Business::find($asset->business_id);
        if (!$business) {
            return [];
        }

        $asset->loadMissing(['model', 'affiliate']);
        $staffName = $staff->name ?? 'Staf';
        $branchName = $asset->affiliate?->name ?? 'Cabang';
        $modelName = $asset->model?->name ?? 'Unit';
        $unitCode = $asset->asset_code ?? '-';

        $ownerUserIds = \App\Models\BusinessMember::where('business_id', $asset->business_id)
            ->where('is_active', true)
            ->where('role', 'owner')
            ->pluck('user_id')
            ->all();

        if ($business->owner_id) {
            $ownerUserIds[] = $business->owner_id;
        }

        $recipientIds = array_values(array_unique(array_filter(
            $ownerUserIds,
            fn ($uid) => (string) $uid !== (string) $staff->id
        )));

        if (empty($recipientIds)) {
            return [];
        }

        return $this->notifyUsers(
            (int) $asset->business_id,
            $asset->affiliate_id ? (int) $asset->affiliate_id : null,
            $recipientIds,
            'inventory',
            'unit_approval_requested',
            'Pengajuan Unit Baru Cabang',
            "{$staffName} di cabang {$branchName} mendaftarkan {$modelName} ({$unitCode}).",
            '/inventory',
            [
                'business_id' => (int) $asset->business_id,
                'asset_id' => (int) $asset->id,
                'branch_id' => $asset->affiliate_id ? (int) $asset->affiliate_id : null,
                'branch_name' => $branchName,
                'model_name' => $modelName,
                'asset_code' => $unitCode,
                'staff_id' => $staff->id,
                'staff_name' => $staffName,
                'status' => 'pending_approval',
                'target_route' => 'inventory',
            ],
            "unit.approval_requested:{$asset->id}"
        );
    }

    /**
     * Mark owner unit approval notifications as decided once reviewed.
     */
    public function markUnitApprovalNotificationDecided(Asset $asset, string $resolvedStatus, ?string $reason = null): void
    {
        $notifications = TenantNotification::withoutGlobalScopes()
            ->where('business_id', $asset->business_id)
            ->where('type', 'unit_approval_requested')
            ->get();

        foreach ($notifications as $notification) {
            $payload = is_array($notification->action_payload) ? $notification->action_payload : [];
            if ((int) ($payload['asset_id'] ?? 0) !== (int) $asset->id) {
                continue;
            }
            $payload['status'] = $resolvedStatus;
            if ($reason !== null && trim($reason) !== '') {
                $payload['rejection_reason'] = trim($reason);
            }
            $notification->update([
                'action_payload' => $payload,
                'read_at' => $notification->read_at ?? Carbon::now(),
            ]);
        }
    }

    /**
     * Triggered when Owner approves a pending branch unit registration.
     */
    public function notifyUnitApproved(Asset $asset, User $owner): ?TenantNotification
    {
        $this->markUnitApprovalNotificationDecided($asset, 'approved');

        if (!$asset->submitted_by || (string) $asset->submitted_by === (string) $owner->id) {
            return null;
        }

        $asset->loadMissing(['model', 'affiliate']);
        $branchName = $asset->affiliate?->name ?? 'Cabang';
        $modelName = $asset->model?->name ?? 'Unit';
        $unitCode = $asset->asset_code ?? '-';
        $ownerName = $owner->name ?? 'Owner';

        return $this->notify(
            (int) $asset->business_id,
            $asset->affiliate_id ? (int) $asset->affiliate_id : null,
            (string) $asset->submitted_by,
            'inventory',
            'unit_approved',
            'Unit Baru Disetujui',
            "Pengajuan unit {$modelName} ({$unitCode}) di cabang {$branchName} telah disetujui oleh {$ownerName} dan kini berstatus Siap Sewa.",
            '/inventory',
            [
                'business_id' => (int) $asset->business_id,
                'asset_id' => (int) $asset->id,
                'branch_id' => $asset->affiliate_id ? (int) $asset->affiliate_id : null,
                'asset_code' => $unitCode,
                'model_name' => $modelName,
                'status' => 'ready',
                'target_route' => 'inventory',
            ],
            "unit.approved:{$asset->id}:{$asset->submitted_by}"
        );
    }

    /**
     * Triggered when Owner rejects a pending branch unit registration.
     */
    public function notifyUnitRejected(Asset $asset, User $owner, ?string $reason = null): ?TenantNotification
    {
        $cleanReason = $reason !== null ? trim($reason) : null;
        $this->markUnitApprovalNotificationDecided($asset, 'rejected', $cleanReason);

        if (!$asset->submitted_by || (string) $asset->submitted_by === (string) $owner->id) {
            return null;
        }

        $asset->loadMissing(['model', 'affiliate']);
        $branchName = $asset->affiliate?->name ?? 'Cabang';
        $modelName = $asset->model?->name ?? 'Unit';
        $unitCode = $asset->asset_code ?? '-';
        $ownerName = $owner->name ?? 'Owner';
        $reasonText = ($cleanReason !== null && $cleanReason !== '') ? " Alasan: {$cleanReason}" : '';

        return $this->notify(
            (int) $asset->business_id,
            $asset->affiliate_id ? (int) $asset->affiliate_id : null,
            (string) $asset->submitted_by,
            'inventory',
            'unit_rejected',
            'Pengajuan Unit Ditolak',
            "Pengajuan unit {$modelName} ({$unitCode}) di cabang {$branchName} ditolak oleh {$ownerName}.{$reasonText}",
            '/inventory',
            [
                'business_id' => (int) $asset->business_id,
                'asset_id' => (int) $asset->id,
                'branch_id' => $asset->affiliate_id ? (int) $asset->affiliate_id : null,
                'asset_code' => $unitCode,
                'model_name' => $modelName,
                'status' => 'rejected',
                'rejection_reason' => $cleanReason,
                'target_route' => 'inventory',
            ],
            "unit.rejected:{$asset->id}:{$asset->submitted_by}"
        );
    }

    /**
     * Triggered when an uncollected booking passes start_at + grace_period_minutes
     * and transitions to `late_pickup` (e.g. DP paid or auto-expire disabled).
     */
    public function notifyBookingLatePickup(Booking $booking, ?Carbon $graceDeadline = null): array
    {
        $business = Business::find($booking->business_id);
        if (!$business) {
            return [];
        }

        $recipientIds = $this->getBookingNotificationRecipientIds($booking, $business);
        if (empty($recipientIds)) {
            return [];
        }

        $customerName = $booking->customer?->name ?? 'Pelanggan';
        $effectiveDeadline = $graceDeadline
            ?? ($booking->grace_extended_until ? Carbon::parse($booking->grace_extended_until) : null)
            ?? ($booking->grace_expires_at ? Carbon::parse($booking->grace_expires_at) : Carbon::now());

        $title = "Booking Terlambat Ambil (#{$booking->booking_code})";
        $body = "Booking #{$booking->booking_code} a.n. {$customerName} melewati batas waktu pengambilan";

        $payload = [
            'booking_id' => $booking->id,
            'booking_code' => $booking->booking_code,
            'customer_name' => $customerName,
            'status' => $booking->status,
            'grace_deadline' => $effectiveDeadline->toIso8601String(),
        ];

        $dedupPrefix = "booking.late_pickup:{$booking->id}:{$effectiveDeadline->timestamp}";

        return $this->notifyUsers(
            $booking->business_id,
            $booking->affiliate_id,
            $recipientIds,
            'rental',
            'booking.late_pickup',
            $title,
            $body,
            '/bookings',
            $payload,
            $dedupPrefix
        );
    }
}
