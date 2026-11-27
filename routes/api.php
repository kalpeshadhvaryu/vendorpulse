<?php

use App\Http\Controllers\Api\V1\AiAssistController;
use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Controllers\Api\V1\CloudflareZoneController;
use App\Http\Controllers\Api\V1\DashboardAnalyticsController;
use App\Http\Controllers\Api\V1\DnsDomainController;
use App\Http\Controllers\Api\V1\ReportPdfController;
use App\Http\Controllers\Api\V1\DomainSocialAccountController;
use App\Http\Controllers\Api\V1\EmailDeliverabilityTestController;
use App\Http\Controllers\Api\V1\EmailLogController;
use App\Http\Controllers\Api\V1\EmailMailboxController;
use App\Http\Controllers\Api\V1\ExperienceMonitoringController;
use App\Http\Controllers\Api\V1\InvoiceController;
use App\Http\Controllers\Api\V1\MarketingSeoController;
use App\Http\Controllers\Api\V1\MonitoringCheckController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OrganizationManagementController;
use App\Http\Controllers\Api\V1\OrganizationSmtpSettingsController;
use App\Http\Controllers\Api\V1\SeoKeywordController;
use App\Http\Controllers\Api\V1\SystemSettingsController;
use App\Http\Controllers\Api\V1\VaptWebHealthController;
use App\Http\Controllers\Api\V1\VendorController;
use App\Http\Controllers\Api\V1\VendorEmailController;
use App\Http\Controllers\Public\PublicToolsController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('auth/register', [AuthController::class, 'register']);
    Route::post('auth/login', [AuthController::class, 'login']);

    Route::middleware('throttle:5,1')->group(function (): void {
        Route::post('auth/forgot-password', [AuthController::class, 'forgotPassword']);
    });

    Route::middleware('throttle:10,1')->group(function (): void {
        Route::post('auth/reset-password', [AuthController::class, 'resetPassword']);
    });

    Route::middleware('throttle:6,1')->group(function (): void {
        Route::post('auth/forgot-password', [AuthController::class, 'forgotPassword']);
        Route::post('auth/reset-password', [AuthController::class, 'resetPassword']);
    });

    Route::middleware('throttle:20,60')->group(function (): void {
        Route::post('public/dns-check', [PublicToolsController::class, 'dnsCheck']);
        Route::post('public/whois-check', [PublicToolsController::class, 'whoisCheck']);
    });

    Route::middleware('throttle:10,60,email-test-create')->post('public/email-test', [PublicToolsController::class, 'createEmailTest']);
    Route::middleware('throttle:120,1,email-test-poll')
        ->get('public/email-test/{token}', [PublicToolsController::class, 'showEmailTest'])
        ->where('token', '[a-zA-Z0-9]{6,32}');

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::post('monitoring-checks/{monitoring_check_id}/reassign', [MonitoringCheckController::class, 'reassign']);
        Route::get('organizations/users', [OrganizationManagementController::class, 'users']);
        Route::get('organizations/users/{user}', [OrganizationManagementController::class, 'showUser']);
        Route::patch('organizations/users/{user}', [OrganizationManagementController::class, 'updateUser']);
        Route::delete('organizations/users/{user}', [OrganizationManagementController::class, 'destroyUser']);
        Route::post('organizations/users/{user}/restore', [OrganizationManagementController::class, 'restoreUser']);
        Route::patch('organizations/users/{user}/global-access', [OrganizationManagementController::class, 'updateUserGlobalAccess']);
        Route::get('organizations', [OrganizationManagementController::class, 'index']);
        Route::post('organizations', [OrganizationManagementController::class, 'store']);
        Route::get('organizations/{organization}', [OrganizationManagementController::class, 'show']);
        Route::patch('organizations/{organization}', [OrganizationManagementController::class, 'update']);
        Route::delete('organizations/{organization}', [OrganizationManagementController::class, 'destroy']);
        Route::post('organizations/{organization}/restore', [OrganizationManagementController::class, 'restore']);
        Route::delete('organizations/{organization}/force', [OrganizationManagementController::class, 'forceDestroy']);
        Route::post('organizations/{organization}/members', [OrganizationManagementController::class, 'attachMember']);
        Route::patch('organizations/{organization}/members/{user}', [OrganizationManagementController::class, 'updateMember']);
        Route::delete('organizations/{organization}/members/{user}', [OrganizationManagementController::class, 'detachMember']);
        Route::post('organizations/{organization}/users', [OrganizationManagementController::class, 'createUser']);
        Route::get('settings/management-email-notifications', [SystemSettingsController::class, 'showManagementEmailNotifications']);
        Route::put('settings/management-email-notifications', [SystemSettingsController::class, 'updateManagementEmailNotifications']);
        Route::get('settings/startup-health', [SystemSettingsController::class, 'startupHealth']);
        Route::get('settings/main-smtp', [SystemSettingsController::class, 'showMainSmtpSettings']);
        Route::put('settings/main-smtp', [SystemSettingsController::class, 'updateMainSmtpSettings']);
        Route::post('settings/main-smtp/test', [SystemSettingsController::class, 'sendMainSmtpTestEmail']);
        Route::get('settings/integrations', [SystemSettingsController::class, 'showIntegrationSettings']);
        Route::put('settings/integrations', [SystemSettingsController::class, 'updateIntegrationSettings']);

        // Option B: company Cloudflare catalog (admin) + assigned domains (org).
        Route::get('cloudflare/status', [CloudflareZoneController::class, 'status']);
        Route::get('admin/cloudflare/zones', [CloudflareZoneController::class, 'adminIndex']);
        Route::post('admin/cloudflare/zones/sync', [CloudflareZoneController::class, 'sync']);
        Route::patch('admin/cloudflare/zones/{cloudflare_zone}/assign', [CloudflareZoneController::class, 'assign'])
            ->whereUuid('cloudflare_zone');

        // Screenshot bytes: auth only (org header optional). Scoped route model binding caused 404s.
        Route::get(
            'experience-monitoring-screenshots/{experience_monitoring_screenshot}/file',
            [ExperienceMonitoringController::class, 'screenshotFile']
        );

        Route::middleware('organization.context')->group(function (): void {
            Route::get('dashboard/trends', [DashboardAnalyticsController::class, 'trends']);
            Route::get('dashboard/monitoring-create-fallbacks', [DashboardAnalyticsController::class, 'monitoringCreateFallbacks']);
            Route::post('vendors/{id}/restore', [VendorController::class, 'restore']);
            Route::apiResource('vendors', VendorController::class);
            Route::apiResource('vendor-emails', VendorEmailController::class);
            Route::apiResource('invoices', InvoiceController::class);
            Route::get('monitoring-checks/{monitoring_check}/logs', [MonitoringCheckController::class, 'logs']);
            Route::get('monitoring-checks/{monitoring_check}/logs/flush-preview', [MonitoringCheckController::class, 'previewLogFlush']);
            Route::post('monitoring-checks/{monitoring_check}/logs/flush', [MonitoringCheckController::class, 'flushLogs']);
            Route::get('monitoring-checks/{monitoring_check}/log-summary', [MonitoringCheckController::class, 'logSummary']);
            Route::get('monitoring-checks/{monitoring_check}/server-analytics', [MonitoringCheckController::class, 'serverAnalytics']);
            Route::post('monitoring-checks/{monitoring_check}/run', [MonitoringCheckController::class, 'run']);
            Route::get('monitoring/logs/flush-preview', [MonitoringCheckController::class, 'previewOrganizationLogFlush']);
            Route::post('monitoring/logs/flush', [MonitoringCheckController::class, 'flushOrganizationLogs']);
            Route::apiResource('monitoring-checks', MonitoringCheckController::class);

            Route::get('experience-monitoring-tests/{experience_monitoring_test}/runs', [ExperienceMonitoringController::class, 'runs']);
            Route::get('experience-monitoring-tests/{experience_monitoring_test}/metrics', [ExperienceMonitoringController::class, 'metrics']);
            Route::get('experience-monitoring-tests/{experience_monitoring_test}/report', [ExperienceMonitoringController::class, 'report']);
            Route::get('experience-monitoring-tests/{experience_monitoring_test}/report.pdf', [ReportPdfController::class, 'vapt'])
                ->whereUuid('experience_monitoring_test');
            Route::get('experience-monitoring-tests/{experience_monitoring_test}/screenshots', [ExperienceMonitoringController::class, 'screenshots']);
            Route::get('experience-monitoring-tests/{experience_monitoring_test}/history/flush-preview', [ExperienceMonitoringController::class, 'previewHistoryFlush']);
            Route::post('experience-monitoring-tests/{experience_monitoring_test}/history/flush', [ExperienceMonitoringController::class, 'flushHistory']);
            Route::post('experience-monitoring-tests/{experience_monitoring_test}/trigger', [ExperienceMonitoringController::class, 'trigger']);
            Route::get('experience-monitoring/history/flush-preview', [ExperienceMonitoringController::class, 'previewOrganizationHistoryFlush']);
            Route::post('experience-monitoring/history/flush', [ExperienceMonitoringController::class, 'flushOrganizationHistory']);
            Route::apiResource('experience-monitoring-tests', ExperienceMonitoringController::class);

            Route::post('reports/pdf/{type}', [ReportPdfController::class, 'store'])
                ->where('type', 'port-checker|url-checker|dns-check|website-speedtest|vapt|on-page-seo|security-audit');

            Route::post('email-mailboxes/{email_mailbox}/test-connection', [EmailMailboxController::class, 'testConnection']);
            Route::apiResource('email-mailboxes', EmailMailboxController::class);
            Route::get('email-logs', [EmailLogController::class, 'index']);
            Route::get('email-logs/{email_log}', [EmailLogController::class, 'show']);

            Route::get('organization/smtp-settings', [OrganizationSmtpSettingsController::class, 'show']);
            Route::put('organization/smtp-settings', [OrganizationSmtpSettingsController::class, 'update']);
            Route::post('organization/smtp-settings/test', [OrganizationSmtpSettingsController::class, 'sendTestEmail']);

            Route::get('notifications', [NotificationController::class, 'index']);
            Route::patch('notifications/{id}/read', [NotificationController::class, 'markAsRead']);

            Route::post('vapt-web-health/url-checker', [VaptWebHealthController::class, 'urlChecker']);
            Route::post('vapt-web-health/website-speedtest', [VaptWebHealthController::class, 'websiteSpeedtest']);
            Route::get('vapt-web-health/website-speedtest-runs', [VaptWebHealthController::class, 'websiteSpeedtestRuns']);
            Route::post('vapt-web-health/dns-check', [VaptWebHealthController::class, 'dnsCheck']);
            Route::post('vapt-web-health/port-checker', [VaptWebHealthController::class, 'portChecker']);
            Route::post('vapt-web-health/security-audit', [VaptWebHealthController::class, 'securityAudit']);
            Route::get('vapt-web-health/email-tests', [EmailDeliverabilityTestController::class, 'index']);
            Route::post('vapt-web-health/email-tests', [EmailDeliverabilityTestController::class, 'store']);
            Route::get('vapt-web-health/email-tests/{email_deliverability_test}', [EmailDeliverabilityTestController::class, 'show'])
                ->whereUuid('email_deliverability_test');
            Route::get('cloudflare/domains', [CloudflareZoneController::class, 'index']);
            Route::get('cloudflare/domains/{cloudflare_zone}', [CloudflareZoneController::class, 'show'])->whereUuid('cloudflare_zone');
            Route::post('cloudflare/domains/{cloudflare_zone}/refresh', [CloudflareZoneController::class, 'refresh'])->whereUuid('cloudflare_zone');
            Route::post('cloudflare/domains/{cloudflare_zone}/purge-cache', [CloudflareZoneController::class, 'purgeCache'])->whereUuid('cloudflare_zone');

            // DNS management: Cloudflare (live API) or manual (stored in VendorPulse).
            Route::get('dns/domains', [DnsDomainController::class, 'index']);
            Route::post('dns/domains', [DnsDomainController::class, 'store']);
            Route::get('dns/domains/{dns_domain}', [DnsDomainController::class, 'show'])->whereUuid('dns_domain');
            Route::patch('dns/domains/{dns_domain}', [DnsDomainController::class, 'update'])->whereUuid('dns_domain');
            Route::delete('dns/domains/{dns_domain}', [DnsDomainController::class, 'destroy'])->whereUuid('dns_domain');
            Route::get('dns/domains/{dns_domain}/records', [DnsDomainController::class, 'records'])->whereUuid('dns_domain');
            Route::post('dns/domains/{dns_domain}/records', [DnsDomainController::class, 'storeRecord'])->whereUuid('dns_domain');
            Route::patch('dns/domains/{dns_domain}/records/{dns_record}', [DnsDomainController::class, 'updateRecord'])->whereUuid('dns_domain');
            Route::delete('dns/domains/{dns_domain}/records/{dns_record}', [DnsDomainController::class, 'destroyRecord'])->whereUuid('dns_domain');

            Route::post('marketing-seo/on-page-audit', [MarketingSeoController::class, 'onPageAudit']);
            Route::get('marketing-seo/keywords', [SeoKeywordController::class, 'index']);
            Route::post('marketing-seo/keywords', [SeoKeywordController::class, 'store']);
            Route::post('marketing-seo/keywords/discover', [SeoKeywordController::class, 'discover']);
            Route::post('marketing-seo/keywords/import', [SeoKeywordController::class, 'import']);
            Route::get('marketing-seo/keywords/{seo_keyword}', [SeoKeywordController::class, 'show'])->whereUuid('seo_keyword');
            Route::patch('marketing-seo/keywords/{seo_keyword}', [SeoKeywordController::class, 'update'])->whereUuid('seo_keyword');
            Route::delete('marketing-seo/keywords/{seo_keyword}', [SeoKeywordController::class, 'destroy'])->whereUuid('seo_keyword');
            Route::post('marketing-seo/keywords/{seo_keyword}/check', [SeoKeywordController::class, 'check'])->whereUuid('seo_keyword');

            Route::get('ai/assist/status', [AiAssistController::class, 'status']);
            Route::post('ai/assist/finding', [AiAssistController::class, 'finding']);
            Route::post('ai/assist/chat', [AiAssistController::class, 'chat']);
            Route::get('ai/assist/threads', [AiAssistController::class, 'threads']);
            Route::post('ai/assist/threads', [AiAssistController::class, 'storeThread']);
            Route::get('ai/assist/threads/{thread}', [AiAssistController::class, 'showThread'])->whereUuid('thread');
            Route::patch('ai/assist/threads/{thread}', [AiAssistController::class, 'updateThread'])->whereUuid('thread');
            Route::post('ai/assist/threads/{thread}/restore', [AiAssistController::class, 'restoreThread'])->whereUuid('thread');
            Route::delete('ai/assist/threads/{thread}', [AiAssistController::class, 'destroyThread'])->whereUuid('thread');
            Route::delete('ai/assist/threads/{thread}/force', [AiAssistController::class, 'forceDestroyThread'])->whereUuid('thread');
            Route::get('social-accounts', [DomainSocialAccountController::class, 'index']);
            Route::post('social-accounts', [DomainSocialAccountController::class, 'store']);
            Route::patch('social-accounts/{domain_social_account}', [DomainSocialAccountController::class, 'update']);
            Route::delete('social-accounts/{domain_social_account}', [DomainSocialAccountController::class, 'destroy']);
        });
    });
});

Route::middleware(['auth:sanctum', 'organization.context'])
    ->get('social-accounts', [DomainSocialAccountController::class, 'index']);
Route::middleware(['auth:sanctum', 'organization.context'])
    ->post('social-accounts', [DomainSocialAccountController::class, 'store']);
Route::middleware(['auth:sanctum', 'organization.context'])
    ->patch('social-accounts/{domain_social_account}', [DomainSocialAccountController::class, 'update']);
Route::middleware(['auth:sanctum', 'organization.context'])
    ->delete('social-accounts/{domain_social_account}', [DomainSocialAccountController::class, 'destroy']);
