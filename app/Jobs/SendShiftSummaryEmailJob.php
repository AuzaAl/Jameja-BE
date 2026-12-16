<?php

namespace App\Jobs;

use App\Enums\Role;
use App\Mail\ShiftClosedSummaryMail;
use App\Models\OperationalSetting;
use App\Models\Outlet;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;

class SendShiftSummaryEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $shiftId) {}

    public function handle(): void
    {
        $shift = Shift::query()->with(['closedBy', 'openedBy'])->find($this->shiftId);

        if ($shift === null) {
            return;
        }

        $setting = OperationalSetting::forOutlet((int) $shift->outlet_id);
        $tolerance = (int) ($setting->cash_tolerance_amount ?? 10000);
        $exceedsTolerance = abs((int) ($shift->cash_difference ?? 0)) > $tolerance;
        $outlet = Outlet::query()->find($shift->outlet_id);
        $outletName = $outlet !== null ? $outlet->name : 'JaMeja Outlet';

        $recipients = User::query()
            ->where('is_active', true)
            ->where(function ($query) use ($shift): void {
                $query->whereNull('outlet_id')->orWhere('outlet_id', $shift->outlet_id);
            })
            ->whereHas('roles', function ($query): void {
                $query->whereIn('name', [Role::Admin->value, Role::Supervisor->value]);
            })
            ->pluck('email')
            ->filter(fn ($email): bool => is_string($email) && $email !== '')
            ->unique()
            ->values();

        foreach ($recipients as $email) {
            Mail::to($email)->send(new ShiftClosedSummaryMail(
                shift: $shift,
                outletName: $outletName,
                exceedsTolerance: $exceedsTolerance,
            ));
        }
    }
}
