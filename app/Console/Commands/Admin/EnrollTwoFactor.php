<?php

namespace App\Console\Commands\Admin;

use App\Models\AdminActionLog;
use App\Models\Users\User;
use App\Services\Auth\AdminTwoFactor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

class EnrollTwoFactor extends Command
{
    protected $signature = 'olm:2fa:enroll {email : The email of the admin to enrol}';

    protected $description = 'Enrol or replace the authenticator app for an admin account';

    public function handle(Google2FA $google2fa, AdminTwoFactor $twoFactor): int
    {
        $user = User::where('email', $this->argument('email'))->first();

        if (! $user) {
            $this->error('User not found.');

            return self::FAILURE;
        }

        if (! $twoFactor->isAdmin($user)) {
            $this->error('Only admin and superadmin accounts can be enrolled.');

            return self::FAILURE;
        }

        if ($twoFactor->isEnrolled($user)
            && ! $this->confirm('This account is already enrolled. Replace its authenticator and recovery codes?')) {
            return self::FAILURE;
        }

        $secret = $google2fa->generateSecretKey();

        $this->line("Account: OpenLitterMap ({$user->email})");
        $this->line("Secret:  {$secret}");
        $this->line('Add this to an authenticator app as a time-based key, then enter the current code.');

        $step = $google2fa->verifyKeyNewer($secret, (string) $this->ask('Current 6-digit code'), 0, 1);

        if (! is_int($step)) {
            $this->error('Incorrect code. Nothing was changed.');

            return self::FAILURE;
        }

        $recoveryCodes = AdminTwoFactor::generateRecoveryCodes();

        DB::transaction(function () use ($user, $secret, $recoveryCodes, $step) {
            $user->forceFill([
                'two_factor_secret' => $secret,
                'two_factor_recovery_codes' => array_map(AdminTwoFactor::hashRecoveryCode(...), $recoveryCodes),
                'two_factor_confirmed_at' => now(),
                'two_factor_last_used_step' => $step,
            ])->save();

            AdminActionLog::record('2fa.enrolled', $user->id, ['source' => 'console']);
        });

        $this->info('Enrolled. Recovery codes (shown once — store them offline):');

        foreach ($recoveryCodes as $recoveryCode) {
            $this->line("  {$recoveryCode}");
        }

        $this->line('Use the next code the app shows for the first browser challenge.');

        return self::SUCCESS;
    }
}
