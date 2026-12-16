<?php

namespace App\Jobs;

use App\Enums\Role;
use App\Mail\SensitiveActionAlertMail;
use App\Models\OperationalSetting;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;

class SendOperationalAlertEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * @param  array<string, string>  $details
     */
    public function __construct(
        public int $outletId,
        public string $alertTitle,
        public string $summary,
        public array $details = [],
    ) {}

    public function handle(): void
    {
        $setting = OperationalSetting::forOutlet($this->outletId);
        $prefs = $setting->resolvedNotificationPreferences();

        if (! $prefs['voidAlert']) {
            return;
        }

        $outlet = Outlet::query()->find($this->outletId);
        $outletName = $outlet !== null ? $outlet->name : 'JaMeja Outlet';

        $recipients = User::query()
            ->where('is_active', true)
            ->where(function ($query): void {
                $query->whereNull('outlet_id')->orWhere('outlet_id', $this->outletId);
            })
            ->whereHas('roles', function ($query): void {
                $query->whereIn('name', [Role::Admin->value, Role::Supervisor->value]);
            })
            ->pluck('email')
            ->filter(fn ($email): bool => is_string($email) && $email !== '')
            ->unique()
            ->values();

        foreach ($recipients as $email) {
            Mail::to($email)->send(new SensitiveActionAlertMail(
                outletName: $outletName,
                alertTitle: $this->alertTitle,
                summary: $this->summary,
                details: $this->details,
            ));
        }
    }
}
