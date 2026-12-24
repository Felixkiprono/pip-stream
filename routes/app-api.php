<?php

use App\Http\Controllers\AccessRequestController;
use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Admin\AuditController;
use App\Http\Controllers\Admin\BotController;
use App\Http\Controllers\Admin\InboxController;
use App\Http\Controllers\Admin\InsightsController;
use App\Http\Controllers\Admin\MailController;
use App\Http\Controllers\Admin\MemberController;
use App\Http\Controllers\Admin\PlanController;
use App\Http\Controllers\Admin\ProfileController;
use App\Http\Controllers\Admin\TeamController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\BrokerController;
use App\Http\Controllers\ChannelController;
use App\Http\Controllers\ConsentController;
use App\Http\Controllers\DetailController;
use App\Http\Controllers\FeedbackController;
use App\Http\Controllers\GoogleSignInController;
use App\Http\Controllers\HistoryController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\HostingController;
use App\Http\Controllers\SandboxController;
use App\Http\Controllers\SecurityController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\TelegramController;
use App\Http\Controllers\VisitController;
use App\Pipstream\AdminPath;
use App\Pipstream\Security\Google\GoogleClient;
use Illuminate\Support\Facades\Route;

// ---------------------------------------------------------------- auth
Route::get('auth/me', [AuthController::class, 'me']);
Route::get('founding', [AuthController::class, 'founding']);
Route::get('status', [\App\Http\Controllers\StatusController::class, 'show'])->middleware('throttle:60,1');
Route::post('visit', [VisitController::class, 'store'])->middleware('throttle:visits');
// prices (USD, with an optional estimate in another currency) and "Get early access" (signed in or not)
Route::get('pricing', [AccessRequestController::class, 'pricing']);
Route::post('early-access', [AccessRequestController::class, 'store'])->middleware('throttle:early-access');
// cookie banner choices (a record only; the choice itself lives in the browser)
Route::post('consent', [ConsentController::class, 'store'])->middleware('throttle:30,1');
Route::middleware('throttle:auth')->group(function () {
    Route::post('auth/register', [AuthController::class, 'register']);
    Route::post('auth/login', [AuthController::class, 'login']);
    Route::post('auth/forgot-password', [AuthController::class, 'forgot']);
    Route::post('auth/reset-password', [AuthController::class, 'reset']);
    Route::post('auth/2fa', [AuthController::class, 'verifyCode']);
    Route::post('auth/2fa/resend', [AuthController::class, 'resendCode']);
    Route::post('auth/verify-email', [AuthController::class, 'verifyEmail']);
    Route::get('auth/2fa/pending', [AuthController::class, 'pendingCode']);
    Route::get('auth/google/pending', [GoogleSignInController::class, 'pending']);
    Route::post('auth/google/complete', [GoogleSignInController::class, 'complete']);
});
// staff sign in at the hidden admin path only (AdminPath), never through the customer /login
Route::post(AdminPath::segment().'/login', [AuthController::class, 'adminLogin'])->middleware('throttle:auth');
Route::get('auth/google/enabled', fn (GoogleClient $g) => ['enabled' => $g->configured()]);
Route::post('auth/logout', [AuthController::class, 'logout'])->middleware('auth');

Route::middleware(['auth', 'active'])->group(function () {
    Route::post('legal/accept', [AuthController::class, 'acceptLegal']);

    // ------------------------------------------------------------ home
    Route::get('home', [HomeController::class, 'home']);
    Route::get('pulse', [HomeController::class, 'pulse']);
    Route::get('stats', [HomeController::class, 'stats']);
    Route::get('trades', [HomeController::class, 'trades']);
    Route::get('positions', [HomeController::class, 'positions']);
    Route::get('alerts', [HomeController::class, 'alerts']);
    Route::post('alerts/read', [HomeController::class, 'markRead']);
    Route::get('alerts/{id}', [DetailController::class, 'alert']);
    Route::get('trades/{position}', [DetailController::class, 'position']);
    Route::post('trades/close-practice', [HomeController::class, 'closeAllPractice'])->middleware('throttle:writes');
    Route::post('trades/{position}/take-half', [HomeController::class, 'takeHalf'])->middleware('throttle:writes');
    Route::post('trades/{position}/close', [HomeController::class, 'closePractice'])->middleware('throttle:writes');
    Route::get('signals/{signal}', [DetailController::class, 'signal']);
    Route::post('pause', [HomeController::class, 'pause']);
    Route::get('health', [HomeController::class, 'health']);

    // ------------------------------------------------------------ automation history (own records only)
    Route::get('history', [HistoryController::class, 'index']);
    Route::get('history/export', [HistoryController::class, 'export'])->middleware('throttle:installer');
    Route::get('history/{signal}', [HistoryController::class, 'show']);
    Route::get('history/{signal}/replay', [HistoryController::class, 'replay']);

    // ------------------------------------------------------------ sandbox (reads a post, never trades)
    Route::post('sandbox/decode', [SandboxController::class, 'decode'])->middleware('throttle:writes');

    // ------------------------------------------------------------ feedback
    Route::post('feedback', [FeedbackController::class, 'store'])->middleware('throttle:writes');
    Route::get('feedback', [FeedbackController::class, 'mine']);

    // ------------------------------------------------------------ Telegram linking
    Route::get('telegram', [TelegramController::class, 'show']);
    Route::middleware('throttle:writes')->group(function () {
        Route::post('telegram/phone', [TelegramController::class, 'phone']);
        Route::post('telegram/code', [TelegramController::class, 'code']);
        Route::post('telegram/resend', [TelegramController::class, 'resend']);
        Route::post('telegram/qr', [TelegramController::class, 'qr']);
        Route::post('telegram/password', [TelegramController::class, 'password']);
    });
    Route::get('telegram/requests/{rid}', [TelegramController::class, 'request']);
    Route::get('telegram/channels', [TelegramController::class, 'channels']);
    Route::post('telegram/disconnect', [TelegramController::class, 'disconnect']);
    Route::post('telegram/test', [TelegramController::class, 'test'])->middleware('throttle:admin-test');

    // ------------------------------------------------------------ channels + copy style
    Route::get('trading', [HomeController::class, 'trading']);
    Route::get('channels', [ChannelController::class, 'index']);
    Route::post('channels/follow', [ChannelController::class, 'follow']);
    Route::post('channels/account', [ChannelController::class, 'switchAccount'])->middleware('throttle:writes');
    Route::delete('channels/{channel}', [ChannelController::class, 'unfollow']);
    Route::get('styles', [ChannelController::class, 'styles']);
    Route::put('channels/{channel}/rule', [ChannelController::class, 'rule']);
    Route::get('channels/{channel}/check', [ChannelController::class, 'check']);
    Route::post('channels/{channel}/test', [ChannelController::class, 'startTest'])->middleware('throttle:writes');
    Route::get('channels/{channel}/test/{test}', [ChannelController::class, 'test']);

    // ------------------------------------------------------------ brokers
    Route::get('brokers', [BrokerController::class, 'index']);
    Route::post('brokers', [BrokerController::class, 'store']);
    Route::post('brokers/pair', [BrokerController::class, 'pair']);
    Route::get('brokers/pair/status', [BrokerController::class, 'pairStatus']);
    Route::post('brokers/installer', [BrokerController::class, 'installer'])->middleware('throttle:installer');
    Route::get('brokers/{broker}', [BrokerController::class, 'show']);
    Route::post('brokers/{broker}/test', [BrokerController::class, 'test']);
    Route::get('brokers/{broker}/test/{test}', [BrokerController::class, 'testResult']);
    Route::post('brokers/{broker}/ping', [BrokerController::class, 'ping']);
    Route::post('brokers/{broker}/ea-key', [BrokerController::class, 'eaKey']);
    Route::post('brokers/{broker}/live-confirm', [BrokerController::class, 'confirmLive']);
    Route::delete('brokers/{broker}', [BrokerController::class, 'destroy']);

    // ------------------------------------------------------------ hosted MetaTrader waitlist (nothing is hosted yet)
    Route::get('hosting', [HostingController::class, 'show']);
    Route::post('hosting', [HostingController::class, 'store'])->middleware('throttle:writes');
    Route::post('hosting/withdraw', [HostingController::class, 'withdraw'])->middleware('throttle:writes');
    Route::post('early-access/withdraw', [AccessRequestController::class, 'withdraw'])->middleware('throttle:writes');

    // ------------------------------------------------------------ billing + settings
    Route::get('billing', [BillingController::class, 'show']);
    Route::post('billing/checkout', [BillingController::class, 'checkout']);
    Route::get('settings', [SettingsController::class, 'show']);
    Route::put('settings', [SettingsController::class, 'update']);
    Route::put('settings/password', [SettingsController::class, 'password'])->middleware('throttle:auth');
    Route::post('settings/telegram-alerts', [SettingsController::class, 'telegramAlerts']);
    Route::get('security', [SecurityController::class, 'show']);
    Route::middleware('throttle:auth')->group(function () {
        Route::post('security/2fa/code', [SecurityController::class, 'sendCode']);
        Route::post('security/2fa/enable', [SecurityController::class, 'enable']);
        Route::post('security/2fa/disable', [SecurityController::class, 'disable']);
    });
    Route::post('security/email/verify', [SecurityController::class, 'resendVerify'])->middleware('throttle:auth');
    Route::post('security/email/change', [SecurityController::class, 'changeEmail'])->middleware('throttle:auth');
    Route::delete('security/sessions/{id}', [SecurityController::class, 'revoke']);
    Route::post('security/sessions/revoke-others', [SecurityController::class, 'revokeOthers']);
    Route::post('security/google', [GoogleSignInController::class, 'connect'])->middleware('throttle:auth');
    Route::delete('security/google', [GoogleSignInController::class, 'disconnect']);
    Route::post('settings/telegram-alerts/test', [SettingsController::class, 'telegramAlertsTest'])->middleware('throttle:admin-test');

    // ------------------------------------------------------------ admin
    // staff before the console opens: set up the authenticator app, or enter its code once per sign-in
    Route::middleware(['staff', 'throttle:auth'])->prefix(AdminPath::segment().'/two-factor')->group(function () {
        Route::get('setup', [ProfileController::class, 'setup']);
        Route::post('confirm', [ProfileController::class, 'confirm']);
        Route::post('verify', [ProfileController::class, 'verify']);
    });
    // viewer: read-only · support: + feedback, support inbox, pause/ping/sign out a customer · admin: + the rest
    Route::middleware('admin')->prefix(AdminPath::segment())->group(function () {
        Route::get('overview', [AdminController::class, 'overview']);
        Route::get('dashboard', [AdminController::class, 'dashboard']);
        Route::get('system', [AdminController::class, 'system']);
        Route::get('system/test-report', [AdminController::class, 'testReport']);
        Route::post('system/engine-test', [AdminController::class, 'engineTest'])->middleware('throttle:admin-test')->middleware('role:admin');
        Route::post('system/telegram-test', [AdminController::class, 'telegramTest'])->middleware('throttle:admin-test')->middleware('role:admin');
        Route::post('kill-switch', [AdminController::class, 'killSwitch'])->middleware('role:admin');
        Route::get('channels', [AdminController::class, 'channels']);
        Route::put('channels/{channel}', [AdminController::class, 'updateChannel'])->middleware('role:admin');
        Route::put('parser-profiles/{profile}', [AdminController::class, 'updateProfile'])->middleware('role:admin');
        Route::post('parse-preview', [AdminController::class, 'parsePreview']);
        Route::get('review', [AdminController::class, 'review']);
        Route::get('skipped', [AdminController::class, 'skipped']);
        Route::get('feedback', [FeedbackController::class, 'inbox']);
        Route::put('feedback/{id}', [FeedbackController::class, 'update']);
        Route::get('users', [AdminController::class, 'users']);
        Route::get('users/{user}', [AdminController::class, 'user']);
        Route::post('users/{user}/status', [AdminController::class, 'userStatus'])->middleware('role:admin');
        Route::post('users/{user}/pause', [AdminController::class, 'userPause']);
        Route::post('users/{user}/ping', [AdminController::class, 'userPing']);
        Route::post('users/{user}/trial', [AdminController::class, 'userTrial'])->middleware('role:admin');
        Route::post('users/{user}/sign-out', [AdminController::class, 'userSignOut'])->middleware('throttle:writes');
        // support inbox: what customers wrote to @pip_stream_bot
        Route::get('support', [BotController::class, 'inbox']);
        Route::get('support/{chat}', [BotController::class, 'conversation'])->whereNumber('chat');
        Route::post('support/{chat}', [BotController::class, 'reply'])->whereNumber('chat')->middleware('throttle:writes');
        Route::post('users/{user}/message', [BotController::class, 'message'])->middleware('throttle:writes');
        Route::middleware('superadmin')->group(function () {
            // My profile: the superadmin's own name, email, password, authenticator and sign-ins
            Route::get('profile', [ProfileController::class, 'show']);
            Route::middleware('throttle:auth')->group(function () {
                Route::put('profile', [ProfileController::class, 'update']);
                Route::put('profile/email', [ProfileController::class, 'email']);
                Route::put('profile/password', [ProfileController::class, 'password']);
                Route::post('profile/recovery-codes', [ProfileController::class, 'recoveryCodes']);
                Route::post('profile/replace-authenticator', [ProfileController::class, 'replace']);
            });
            // team: invite staff and set their roles
            Route::get('team', [TeamController::class, 'index']);
            Route::post('team', [TeamController::class, 'store'])->middleware('throttle:writes');
            Route::put('team/{user}', [TeamController::class, 'update'])->middleware('throttle:writes');
            Route::delete('team/{user}', [TeamController::class, 'destroy'])->middleware('throttle:writes');
            Route::post('team/{user}/resend', [TeamController::class, 'resend'])->middleware('throttle:writes');
            Route::post('team/{user}/two-factor-reset', [TeamController::class, 'resetTwoFactor'])->middleware('throttle:writes');
            Route::post('users/{user}/algorithm', [AdminController::class, 'userAlgorithm'])->middleware('throttle:writes');
            Route::post('users/{user}/role', [AdminController::class, 'userRole']);
            // audit log: least privilege, superadmin only
            Route::get('audit', [AuditController::class, 'index']);
            Route::get('audit/export', [AuditController::class, 'export'])->middleware('throttle:admin-test');
            Route::post('audit/verify', [AuditController::class, 'verify'])->middleware('throttle:admin-test');
            Route::get('audit/{uid}', [AuditController::class, 'show']);
            Route::post('users/{user}/two-factor-reset', [AdminController::class, 'userResetTwoFactor'])->middleware('throttle:writes');
            Route::get('hosting', [HostingController::class, 'index']);
            Route::put('hosting/{id}', [HostingController::class, 'update']);
            Route::get('early-access', [AccessRequestController::class, 'index']);
            Route::put('early-access/{id}', [AccessRequestController::class, 'update']);
            // plans and prices (USD); nobody is charged while BILLING_ENABLED=false
            Route::get('plans', [PlanController::class, 'index']);
            Route::post('plans', [PlanController::class, 'store'])->middleware('throttle:writes');
            Route::put('plans/{id}', [PlanController::class, 'update'])->middleware('throttle:writes');
            // member activity report: what each customer has been doing
            Route::get('members', [MemberController::class, 'index']);
            Route::get('members/export', [MemberController::class, 'export'])->middleware('throttle:admin-test');
            Route::get('members/{user}', [MemberController::class, 'show']);
            Route::get('members/{user}/timeline', [MemberController::class, 'timeline']);
            Route::get('members/{user}/export', [MemberController::class, 'exportTimeline'])->middleware('throttle:admin-test');
            Route::get('insights', [InsightsController::class, 'insights']);
            Route::get('revenue', [InsightsController::class, 'revenue']);
            Route::get('brokers', [InsightsController::class, 'brokers']);
            Route::get('activity', [InsightsController::class, 'activity']);
            Route::get('visitors', [InsightsController::class, 'visitors']);
            Route::get('visitors/exclusions', [InsightsController::class, 'exclusions']);
            Route::put('visitors/exclusions', [InsightsController::class, 'saveExclusions'])->middleware('throttle:writes');
            Route::put('visitors/exclusions/browser', [InsightsController::class, 'browserExclusion'])->middleware('throttle:writes');
            Route::get('mail', [MailController::class, 'show']);
            Route::put('mail', [MailController::class, 'update']);
            Route::post('mail/test', [MailController::class, 'test'])->middleware('throttle:admin-test');
            Route::get('google-signin', [GoogleSignInController::class, 'adminShow']);
            Route::put('google-signin', [GoogleSignInController::class, 'adminUpdate']);
            Route::get('bot', [BotController::class, 'show']);
            Route::put('bot', [BotController::class, 'update']);
            Route::post('bot/webhook', [BotController::class, 'webhook']);
            Route::post('bot/test', [BotController::class, 'test'])->middleware('throttle:admin-test');
            Route::get('bot/segments', [BotController::class, 'segments']);
            Route::post('bot/broadcast', [BotController::class, 'broadcast']);
            // in-app Inbox messages to one customer, a group, or everyone
            Route::get('inbox', [InboxController::class, 'index']);
            Route::post('inbox', [InboxController::class, 'store'])->middleware('throttle:writes');
        });
    });
});
