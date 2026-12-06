<?php

namespace App\Console\Commands;

use App\Models\Booking;
use App\Services\BookingService;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ProcessBookingNoShowCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'bookings:process-no-show';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Send grace-period pickup warnings before booking pickup deadline (transitions handled by bookings:process-late-pickups)';

    public function __construct(
        protected BookingService $bookingService,
        protected NotificationService $notificationService
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $now = Carbon::now();
        $warningCutoff = (clone $now)->addMinutes(15);

        $warningCount = 0;

        // Grace Period Warning only (within 15 minutes before grace_expires_at).
        // Expired grace transitions (no_show vs late_pickup vs expired) are handled
        // exclusively by bookings:process-late-pickups so paid bookings respect auto_expire_paid_booking.
        Booking::withoutGlobalScopes()
            ->with(['customer', 'assetModel', 'items.asset.model', 'affiliate'])
            ->whereIn('status', ['booked', 'reserved', 'confirmed'])
            ->whereNotNull('grace_expires_at')
            ->where('grace_expires_at', '>', $now)
            ->where('grace_expires_at', '<=', $warningCutoff)
            ->chunkById(100, function ($bookings) use (&$warningCount) {
                foreach ($bookings as $booking) {
                    try {
                        $notifs = $this->notificationService->notifyBookingGraceWarning($booking);
                        if (!empty($notifs)) {
                            $warningCount += count($notifs);
                        }
                    } catch (\Throwable $e) {
                        Log::warning('ProcessBookingNoShowCommand warning failed', [
                            'booking_id' => $booking->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });

        $this->info("Process no-show warnings complete. Warnings: {$warningCount}.");

        return Command::SUCCESS;
    }
}
