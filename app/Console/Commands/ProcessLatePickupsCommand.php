<?php

namespace App\Console\Commands;

use App\Models\Booking;
use App\Services\BookingService;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessLatePickupsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'bookings:process-late-pickups';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Process late pickup bookings, auto-expire unpaid or fully past-window reservations, and alert branch staff';

    public function __construct(
        protected BookingService $bookingService,
        protected NotificationService $notificationService
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command idempotently.
     */
    public function handle(): int
    {
        $now = Carbon::now();

        $expiredCount = 0;
        $autoNoShowCount = 0;
        $latePickupCount = 0;

        Booking::withoutGlobalScopes()
            ->select(['id', 'business_id', 'affiliate_id', 'start_at', 'end_at', 'grace_expires_at', 'grace_extended_until', 'status'])
            ->with(['business:id,booking_grace_period_minutes,auto_expire_unpaid_booking,auto_expire_paid_booking,late_pickup_end_time_mode'])
            ->whereIn('status', ['booked', 'reserved', 'confirmed', 'late_pickup'])
            ->whereNotNull('start_at')
            ->whereNotNull('end_at')
            ->where('start_at', '<=', $now)
            ->chunkById(100, function ($bookings) use ($now, &$expiredCount, &$autoNoShowCount, &$latePickupCount) {
                foreach ($bookings as $booking) {
                    // Pre-check deadlines before opening a DB transaction or taking a row lock.
                    $preStartAt = Carbon::parse($booking->start_at);
                    $preEndAt = Carbon::parse($booking->end_at);
                    if ($now->lt($preEndAt)) {
                        $prePolicy = $booking->business ? $booking->business->getLatePickupPolicy() : ['booking_grace_period_minutes' => 60];
                        $preDefaultDeadline = $preStartAt->copy()->addMinutes(max(1, (int) ($prePolicy['booking_grace_period_minutes'] ?? 60)));
                        $preExtended = $booking->grace_extended_until
                            ? Carbon::parse($booking->grace_extended_until)
                            : ($booking->grace_expires_at ? Carbon::parse($booking->grace_expires_at) : null);
                        $preDeadline = ($preExtended && $preExtended->gt($preDefaultDeadline)) ? $preExtended : $preDefaultDeadline;
                        if ($now->lte($preDeadline)) {
                            continue;
                        }
                    }

                    try {
                        $notificationAction = null;

                        DB::transaction(function () use (
                            $booking,
                            $now,
                            &$expiredCount,
                            &$autoNoShowCount,
                            &$latePickupCount,
                            &$notificationAction
                        ) {
                            $locked = Booking::withoutGlobalScopes()
                                ->with(['business', 'affiliate', 'customer', 'assetModel', 'items.asset.model', 'payments'])
                                ->lockForUpdate()
                                ->find($booking->id);

                            // Skip if a concurrent check-in/cancel/return already transitioned this booking
                            if (!$locked || !in_array($locked->status, ['booked', 'reserved', 'confirmed', 'late_pickup'], true)) {
                                return;
                            }

                            $startAt = Carbon::parse($locked->start_at);
                            $endAt = Carbon::parse($locked->end_at);

                            // 1. Past full scheduled window (now() >= end_at) -> expire and release stock
                            if ($now->gte($endAt)) {
                                $this->bookingService->expireUncollectedBooking(
                                    $locked,
                                    'Otomatis kedaluwarsa karena melewati batas akhir jadwal sewa.'
                                );
                                $expiredCount++;
                                return;
                            }

                            $policy = $locked->business
                                ? $locked->business->getLatePickupPolicy()
                                : [
                                    'booking_grace_period_minutes' => 60,
                                    'auto_expire_unpaid_booking' => true,
                                    'auto_expire_paid_booking' => false,
                                ];

                            $graceMinutes = max(1, (int) ($policy['booking_grace_period_minutes'] ?? 60));
                            $defaultDeadline = $startAt->copy()->addMinutes($graceMinutes);
                            $extendedDeadline = $locked->grace_extended_until
                                ? Carbon::parse($locked->grace_extended_until)
                                : ($locked->grace_expires_at ? Carbon::parse($locked->grace_expires_at) : null);

                            $effectiveDeadline = ($extendedDeadline && $extendedDeadline->gt($defaultDeadline))
                                ? $extendedDeadline
                                : $defaultDeadline;

                            // Still within grace period
                            if ($now->lte($effectiveDeadline)) {
                                return;
                            }

                            // Respect branch manual no-show preference (booking_auto_noshow = false)
                            $branchAutoNoShow = $locked->affiliate
                                ? ($locked->affiliate->booking_auto_noshow !== null ? (bool) $locked->affiliate->booking_auto_noshow : true)
                                : true;

                            if (!$branchAutoNoShow) {
                                if (!$locked->is_overdue_pickup) {
                                    $locked->update(['is_overdue_pickup' => true]);
                                }
                                return;
                            }

                            // 2. Past grace deadline and before end_at
                            $paidAmount = $locked->netPaidAmount();

                            if ($paidAmount <= 0 && ($policy['auto_expire_unpaid_booking'] ?? true)) {
                                $updated = $this->bookingService->markNoShow(
                                    $locked,
                                    null,
                                    'Otomatis ditandai No-Show karena booking belum dibayar melewati batas waktu pengambilan.',
                                    true
                                );
                                $notificationAction = ['type' => 'auto_noshow', 'booking' => $updated];
                                $autoNoShowCount++;
                                return;
                            }

                            if ($paidAmount > 0 && ($policy['auto_expire_paid_booking'] ?? false)) {
                                $updated = $this->bookingService->markNoShow(
                                    $locked,
                                    null,
                                    'Otomatis ditandai No-Show karena melewati batas waktu pengambilan.',
                                    true
                                );
                                $notificationAction = ['type' => 'auto_noshow', 'booking' => $updated];
                                $autoNoShowCount++;
                                return;
                            }

                            // Retain capacity under late_pickup status & dispatch idempotent branch notification once
                            if ($locked->status !== 'late_pickup' || !$locked->is_late_pickup) {
                                $locked->update([
                                    'status' => 'late_pickup',
                                    'is_late_pickup' => true,
                                    'is_overdue_pickup' => true,
                                ]);
                                $notificationAction = [
                                    'type' => 'late_pickup',
                                    'booking' => $locked->fresh(['customer', 'affiliate', 'business']),
                                    'deadline' => $effectiveDeadline,
                                ];
                                $latePickupCount++;
                            }
                        });

                        if ($notificationAction !== null) {
                            if ($notificationAction['type'] === 'auto_noshow') {
                                $this->notificationService->notifyBookingAutoNoShow($notificationAction['booking']);
                            } elseif ($notificationAction['type'] === 'late_pickup') {
                                $this->notificationService->notifyBookingLatePickup(
                                    $notificationAction['booking'],
                                    $notificationAction['deadline']
                                );
                            }
                        }
                    } catch (\Throwable $e) {
                        Log::warning('ProcessLatePickupsCommand skipped booking after error', [
                            'booking_id' => $booking->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });

        $this->info("Late pickups processed. Expired: {$expiredCount}, Auto No-Show: {$autoNoShowCount}, Late Pickup Flagged: {$latePickupCount}.");

        return Command::SUCCESS;
    }
}
