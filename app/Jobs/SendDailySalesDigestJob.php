<?php

namespace App\Jobs;

use App\Enums\Role;
use App\Mail\DailySalesDigestMail;
use App\Models\OperationalSetting;
use App\Models\Outlet;
use App\Models\User;
use App\Services\Reports\ReportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;

class SendDailySalesDigestJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(ReportService $reports): void
    {
        $from = now()->startOfDay();
        $to = now()->endOfDay();
        $dateLabel = $from->format('d M Y');

        $outlets = Outlet::query()->where('is_active', true)->get();

        foreach ($outlets as $outlet) {
            $setting = OperationalSetting::forOutlet((int) $outlet->id);
            $prefs = $setting->resolvedNotificationPreferences();

            if (! $prefs['dailyDigest'] || $prefs['digestChannel'] !== 'email') {
                continue;
            }

            $sales = $reports->sales((int) $outlet->id, $from, $to, 'daily');
            $topMenus = $reports->menus((int) $outlet->id, $from, $to, 5);

            $recipients = User::query()
                ->where('is_active', true)
                ->where(function ($query) use ($outlet): void {
                    $query->whereNull('outlet_id')->orWhere('outlet_id', $outlet->id);
                })
                ->whereHas('roles', function ($query): void {
                    $query->whereIn('name', [Role::Admin->value, Role::Supervisor->value]);
                })
                ->pluck('email')
                ->filter(fn ($email): bool => is_string($email) && $email !== '')
                ->unique()
                ->values();

            foreach ($recipients as $email) {
                Mail::to($email)->send(new DailySalesDigestMail(
                    outletName: $outlet->name,
                    dateLabel: $dateLabel,
                    summary: $sales['summary'],
                    topMenus: $topMenus,
                ));
            }
        }
    }
}
