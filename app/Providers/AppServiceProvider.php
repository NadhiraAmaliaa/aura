<?php

namespace App\Providers;

use App\Database\Query\Grammars\SqlServer2008Grammar;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\SqlServerConnection;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
// use Carbon\Carbon;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Replace the default SQL Server query grammar with a SQL Server 2008
        // compatible version that uses ROW_NUMBER() instead of OFFSET/FETCH.
        // OFFSET ... ROWS FETCH NEXT ... ROWS ONLY was introduced in SQL Server
        // 2012; SQL Server 2008 / 2008 R2 requires the ROW_NUMBER() approach.
        SqlServerConnection::resolverFor('sqlsrv', function ($connection, $database, $prefix, $config) {
            $conn = new SqlServerConnection($connection, $database, $prefix, $config);
            $conn->setQueryGrammar(new SqlServer2008Grammar($conn));

            return $conn;
        });
        // if (env('DEMO_NOW')) {
        //     Carbon::setTestNow(Carbon::parse(env('DEMO_NOW')));
        // }

        // AURA Mobile tokens work only for an intern whose profile exists (not
        // archived) and until the offline retention window after the end date
        // has passed (Intern::allowsMobileSession()). A refused token gets the
        // standard 401, which the app treats as "sign in again" while keeping
        // its unsent attendance queued.
        Sanctum::authenticateAccessTokensUsing(
            static fn (PersonalAccessToken $token, bool $isValid): bool => $isValid
                && $token->tokenable instanceof User
                && ($token->tokenable->intern?->allowsMobileSession() ?? false)
        );

        // "Lupa password?" email for administrators, in Indonesian and in the
        // style of the other AURA emails. The link is built during the request,
        // like Laravel's default, so it keeps the app's subfolder.
        ResetPassword::toMailUsing(static fn (User $user, string $token): MailMessage => (new MailMessage)
            ->subject('Atur Ulang Password AURA')
            ->view('mail.password-reset', [
                'name' => $user->name,
                'url' => url(route('password.reset', [
                    'token' => $token,
                    'email' => $user->getEmailForPasswordReset(),
                ], false)),
                'expireMinutes' => config('auth.passwords.users.expire'),
            ]));
    }
}