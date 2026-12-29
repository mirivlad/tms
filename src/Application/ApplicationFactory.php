<?php

declare(strict_types=1);

namespace Tms\Application;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Client;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Slim\Factory\AppFactory as SlimAppFactory;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;
use Throwable;
use Tms\Domain\Activity\ActivityRepository;
use Tms\Domain\Attachment\AttachmentPolicy;
use Tms\Domain\Attachment\AttachmentRepository;
use Tms\Domain\Checklist\ChecklistRepository;
use Tms\Domain\Customer\CustomerRepository;
use Tms\Domain\CustomField\CustomFieldRepository;
use Tms\Domain\CustomField\CustomFieldValueCodec;
use Tms\Domain\CustomField\TaskCustomFieldValueRepository;
use Tms\Domain\Discussion\DiscussionReadRepository;
use Tms\Domain\Discussion\DiscussionRepository;
use Tms\Domain\Event\DomainEventRepository;
use Tms\Domain\Notification\InternalNotificationRepository;
use Tms\Domain\Notification\NotificationSettingsRepository;
use Tms\Domain\Notification\ChimePortDeviceRepository;
use Tms\Domain\Notification\SmtpSettingsRepository;
use Tms\Domain\Notification\TelegramLinkTokenRepository;
use Tms\Domain\Notification\TelegramSystemSettingsRepository;
use Tms\Domain\Project\ProjectAttachmentRepository;
use Tms\Domain\Project\ProjectCustomFieldRepository;
use Tms\Domain\Project\ProjectRepository;
use Tms\Domain\Project\ProjectStatusRepository;
use Tms\Domain\Recurrence\RecurrenceSchedule;
use Tms\Domain\Recurrence\TaskRecurrenceRepository;
use Tms\Domain\SavedView\SavedViewQuery;
use Tms\Domain\SavedView\SavedViewRepository;
use Tms\Domain\Status\StatusRepository;
use Tms\Domain\Task\TaskRepository;
use Tms\Domain\Team\TeamInvitationRepository;
use Tms\Domain\Team\TeamRepository;
use Tms\Domain\TaskType\TaskTypeRepository;
use Tms\Domain\User\UserRepository;
use Tms\Domain\UserPreference\UserPreferenceRepository;
use Tms\Domain\Webhook\WebhookDeliveryRepository;
use Tms\Domain\Webhook\WebhookSubscriptionRepository;
use Tms\Application\RegistrationService;
use Tms\Http\Controller\ActivityController;
use Tms\Http\Controller\AdminController;
use Tms\Http\Controller\AttachmentController;
use Tms\Http\Controller\AuthController;
use Tms\Http\Controller\CalendarController;
use Tms\Http\Controller\ChecklistController;
use Tms\Http\Controller\ChimePortPushController;
use Tms\Http\Controller\ChimePortMobileController;
use Tms\Http\Controller\ChimePortIdentityController;
use Tms\Http\Controller\CustomerSearchController;
use Tms\Http\Controller\CustomFieldController;
use Tms\Http\Controller\DashboardController;
use Tms\Http\Controller\DiscussionController;
use Tms\Http\Controller\InternalNotificationController;
use Tms\Http\Controller\NavigationAlertController;
use Tms\Http\Controller\LocaleController;
use Tms\Http\Controller\MetadataController;
use Tms\Http\Controller\NotificationAdminController;
use Tms\Http\Controller\NotificationSettingsController;
use Tms\Http\Controller\PasswordRecoveryController;
use Tms\Http\Controller\PublicController;
use Tms\Http\Controller\ProfileController;
use Tms\Http\Controller\ProjectAttachmentController;
use Tms\Http\Controller\ProjectCustomFieldController;
use Tms\Http\Controller\ProjectController;
use Tms\Http\Controller\ProjectStatusController;
use Tms\Http\Controller\QuickTaskController;
use Tms\Http\Controller\RegistrationController;
use Tms\Http\Controller\RecurrenceController;
use Tms\Http\Controller\SavedViewController;
use Tms\Http\Controller\StatusDefaultsController;
use Tms\Http\Controller\TaskController;
use Tms\Http\Controller\TaskDiscussionController;
use Tms\Http\Controller\TaskBulkController;
use Tms\Http\Controller\TaskDeleteController;
use Tms\Http\Controller\TaskStatusController;
use Tms\Http\Controller\TelegramWebhookController;
use Tms\Http\Controller\TeamController;
use Tms\Http\Controller\TeamInvitationController;
use Tms\Http\Controller\WebhookAdminController;
use Tms\Http\CookiePolicy;
use Tms\Http\Middleware\CsrfMiddleware;
use Tms\Http\Middleware\PersistentLoginMiddleware;
use Tms\Http\Middleware\RequireAdminMiddleware;
use Tms\Http\Middleware\RequireAuthMiddleware;
use Tms\Http\Middleware\SanitizeTaskDescriptionMiddleware;
use Tms\Http\Middleware\UserTimezoneMiddleware;
use Tms\Http\Middleware\UserActivityMiddleware;
use Tms\I18n\Translator;
use Tms\Infrastructure\AttachmentStorage;
use Tms\Infrastructure\Database;
use Tms\Infrastructure\NativeSessionIdRegenerator;
use Tms\Infrastructure\NotificationSecretBoxFactory;
use Tms\Infrastructure\ChimePortPushBridge;
use Tms\Infrastructure\ChimePortBridgeConfig;
use Tms\Infrastructure\SmtpEmailSender;
use Tms\Infrastructure\TelegramBotSender;
use Tms\Infrastructure\TelegramConfigurationProvider;
use Tms\Security\EmailVerificationTokenRepository;
use Tms\Security\PasswordAuthenticator;
use Tms\Security\RegistrationCaptcha;
use Tms\Security\PasswordResetTokenRepository;
use Tms\Security\PersistentLoginService;
use Tms\Security\RememberTokenRepository;
use Tms\Security\SessionManager;
use Tms\Security\TaskDescriptionSanitizer;
use Twig\TwigFunction;

final class ApplicationFactory
{
    public function run(): void
    {
        $appTimezone = $this->env('APP_TIMEZONE', 'UTC');
        $timezoneOffset = $this->configureTimezone($appTimezone);
        $appUrl = $this->requiredEnv('APP_URL');
        $debug = $this->boolEnv('APP_DEBUG', false);
        $sameSite = $this->env('SESSION_SAMESITE', 'Lax');
        $secureCookies = $this->boolEnv('SESSION_SECURE', true);
        $rememberCookieName = $this->env('REMEMBER_COOKIE_NAME', 'tms_remember');
        $rememberDays = max(1, (int) $this->env('REMEMBER_DAYS', '30'));
        $rememberLifetime = new DateInterval('P' . $rememberDays . 'D');
        $attachmentMaxBytes = $this->positiveIntEnv('ATTACHMENT_MAX_BYTES', 10_485_760);
        $attachmentStoragePath = $this->env('ATTACHMENT_STORAGE_PATH', dirname(__DIR__, 2) . '/var/storage/attachments');
        $notificationSecret = NotificationSecretBoxFactory::create(
            $this->env('NOTIFICATION_SECRET', ''),
            $this->env('NOTIFICATION_SECRET_FILE', dirname(__DIR__, 2) . '/var/secrets/notification.key'),
        );
        $telegramBotToken = $this->env('TELEGRAM_BOT_TOKEN', '');
        $telegramBotName = $this->env('TELEGRAM_BOT_NAME', '');
        $telegramWebhookSecret = $this->env('TELEGRAM_WEBHOOK_SECRET', '');
        $telegramProxyEnabled = $this->boolEnv('TELEGRAM_PROXY_ENABLED', false);
        $telegramProxyUrl = $this->env('TELEGRAM_PROXY_URL', '');
        $registrationEnabled = $this->boolEnv('REGISTRATION_ENABLED', false);
        $registrationAutoApprove = $this->boolEnv('REGISTRATION_AUTO_APPROVE_AFTER_EMAIL', true);

        $this->startSession($secureCookies, $sameSite);

        $translator = new Translator(dirname(__DIR__, 2) . '/resources/i18n', $this->env('APP_LOCALE', 'en'));

        $db = (new Database([
            'host' => $this->requiredEnv('DB_HOST'),
            'port' => $this->env('DB_PORT', '3306'),
            'name' => $this->requiredEnv('DB_NAME'),
            'user' => $this->requiredEnv('DB_USER'),
            'password' => $this->requiredEnv('DB_PASS'),
        ]))->connect();
        $this->configureDatabaseTimezone($db, $timezoneOffset);

        $app = SlimAppFactory::create();
        $twig = Twig::create(dirname(__DIR__, 2) . '/templates', ['cache' => false, 'autoescape' => 'html']);

        $descriptionSanitizer = new TaskDescriptionSanitizer();
        $descriptionConverter = new TaskDescriptionConverter($descriptionSanitizer);
        $customValueCodec = new CustomFieldValueCodec();
        $taskListSorter = new TaskListSorter($customValueCodec);
        $dateTimeFormatter = new DateTimeFormatter($appTimezone);
        $twig->getEnvironment()->addFunction(new TwigFunction('t', [$translator, 'trans']));
        $twig->getEnvironment()->addFunction(new TwigFunction('tp', [$translator, 'transPlural']));
        $twig->getEnvironment()->addFunction(new TwigFunction('status_label', [$translator, 'statusLabel']));
        $twig->getEnvironment()->addFunction(new TwigFunction('sanitize_task_html', [$descriptionSanitizer, 'sanitize']));
        $twig->getEnvironment()->addFunction(new TwigFunction('custom_field_display', [$customValueCodec, 'display']));
        $twig->getEnvironment()->addFunction(new TwigFunction('format_database_datetime', [$dateTimeFormatter, 'database']));
        $twig->getEnvironment()->addFunction(new TwigFunction('format_utc_datetime', [$dateTimeFormatter, 'utc']));
        $twig->getEnvironment()->addGlobal('locale', $translator->locale());
        $twig->getEnvironment()->addGlobal('app_url', rtrim($appUrl, '/'));
        $versionPath = dirname(__DIR__, 2) . '/VERSION';
        $appVersion = is_file($versionPath) ? trim((string) file_get_contents($versionPath)) : 'dev';
        $twig->getEnvironment()->addGlobal('app_version', $appVersion !== '' ? $appVersion : 'dev');

        $users = new UserRepository($db);
        $preferences = new UserPreferenceRepository($db, $appTimezone);
        $statuses = new StatusRepository($db);
        $taskTypes = new TaskTypeRepository($db);
        $customers = new CustomerRepository($db);
        $customFields = new CustomFieldRepository($db);
        $customValues = new TaskCustomFieldValueRepository($db);
        $discussions = new DiscussionRepository($db);
        $discussionReads = new DiscussionReadRepository($db);
        $projects = new ProjectRepository($db);
        $projectStatuses = new ProjectStatusRepository($db);
        $projectCustomFields = new ProjectCustomFieldRepository($db);
        $projectAttachments = new ProjectAttachmentRepository($db);
        $tasks = new TaskRepository($db);
        $activity = new ActivityRepository($db);
        $domainEvents = new DomainEventRepository($db);
        $checklists = new ChecklistRepository($db);
        $savedViews = new SavedViewRepository($db);
        $savedViewQuery = new SavedViewQuery();
        $recurrences = new TaskRecurrenceRepository($db);
        $recurrenceSchedule = new RecurrenceSchedule();
        $teams = new TeamRepository($db);
        $teamInvitations = new TeamInvitationRepository($db);
        $attachments = new AttachmentRepository($db);
        $internalNotifications = new InternalNotificationRepository($db);
        $notificationSettings = new NotificationSettingsRepository($db);
        $smtpSettings = new SmtpSettingsRepository($db);
        $telegramLinkTokens = new TelegramLinkTokenRepository($db);
        $telegramSystemSettings = new TelegramSystemSettingsRepository($db);
        $webhookSubscriptions = new WebhookSubscriptionRepository($db, $notificationSecret);
        $webhookDeliveries = new WebhookDeliveryRepository($db);
        $attachmentPolicy = new AttachmentPolicy($attachmentMaxBytes);
        $attachmentStorage = new AttachmentStorage($attachmentStoragePath, dirname(__DIR__, 2) . '/public');
        $sessions = new SessionManager(new NativeSessionIdRegenerator());
        $twig->getEnvironment()->addFunction(new TwigFunction('current_theme', static function () use ($sessions, $preferences): string {
            $userId = $sessions->currentUserId();
            return $userId === null ? 'paper' : $preferences->getForUser($userId)->theme;
        }));
        $twig->getEnvironment()->addFunction(new TwigFunction('current_projects', static function () use ($sessions, $projects): array {
            $userId = $sessions->currentUserId();
            return $userId === null ? [] : $projects->listForUser($userId);
        }));
        $twig->getEnvironment()->addFunction(new TwigFunction('current_notification_count', static function () use ($sessions, $internalNotifications): int {
            $userId = $sessions->currentUserId();
            return $userId === null ? 0 : $internalNotifications->countUnreadForUser($userId);
        }));
        $twig->getEnvironment()->addFunction(new TwigFunction('current_team_invitation_count', static function () use ($sessions, $teamInvitations): int {
            $userId = $sessions->currentUserId();
            return $userId === null ? 0 : $teamInvitations->countPendingForUser($userId);
        }));
        $twig->getEnvironment()->addFunction(new TwigFunction('current_role', static fn (): ?string => $sessions->currentRole()));
        $twig->getEnvironment()->addFunction(new TwigFunction('is_impersonating', static fn (): bool => $sessions->isImpersonating()));
        $passwordAuthenticator = new PasswordAuthenticator($users);
        $registrationCaptcha = new RegistrationCaptcha();
        $dashboardTips = new DashboardTipProvider(dirname(__DIR__, 2) . '/resources/tips');
        $rememberTokens = new RememberTokenRepository($db);
        $resetTokens = new PasswordResetTokenRepository($db);
        $verificationTokens = new EmailVerificationTokenRepository($db);
        $persistentLogin = new PersistentLoginService($rememberTokens, $rememberLifetime);
        $cookiePolicy = new CookiePolicy($secureCookies, $sameSite);
        $userBootstrap = new UserBootstrapService($statuses, $taskTypes, $translator);
        $telegramConfiguration = new TelegramConfigurationProvider(
            $telegramSystemSettings,
            $notificationSecret,
            $telegramBotName,
            $telegramBotToken,
            $telegramWebhookSecret,
            $telegramProxyEnabled,
            $telegramProxyUrl,
        );
        $telegramSender = new TelegramBotSender(new Client(), $telegramConfiguration);
        $emailSender = new SmtpEmailSender($smtpSettings, $notificationSecret);
        $teamInvitationDelivery = new TeamInvitationDeliveryService(
            $notificationSettings,
            $emailSender,
            $telegramSender,
            $appUrl,
            $translator,
        );
        $discussionNotificationService = new DiscussionNotificationService(
            $discussions,
            $teams,
            $internalNotifications,
            $notificationSettings,
            $emailSender,
            $telegramSender,
            $translator,
            $appUrl,
        );
        $taskEventNotifications = new TaskEventNotificationConsumer(
            $tasks,
            $internalNotifications,
            $notificationSettings,
            $emailSender,
            $telegramSender,
            $translator,
            $appUrl,
        );
        $eventBus = new DomainEventBus($domainEvents, [
            new ActivityEventConsumer($activity),
            $discussionNotificationService,
            $taskEventNotifications,
            new WebhookEventConsumer($webhookSubscriptions, $webhookDeliveries),
        ]);
        $eventPublisher = new DomainEventPublisher($db, $eventBus, $appTimezone);
        $passwordRecovery = new PasswordRecoveryService(
            $users,
            $resetTokens,
            $rememberTokens,
            $notificationSettings,
            $emailSender,
            $telegramSender,
            $translator,
            $appUrl,
        );

        $registration = new RegistrationService(
            $users,
            $verificationTokens,
            $userBootstrap,
            $emailSender,
            $translator,
            $appUrl,
            $registrationAutoApprove,
        );
        $twig->getEnvironment()->addGlobal('registration_enabled', $registrationEnabled);

        $twig->getEnvironment()->addFunction(new TwigFunction(
            'task_attachments',
            static function (int $taskId) use ($sessions, $attachments): array {
                $userId = $sessions->currentUserId();
                return $userId === null ? [] : $attachments->listForTask($userId, $taskId);
            },
        ));
        $twig->getEnvironment()->addGlobal('attachment_allowed_extensions', $attachmentPolicy->allowedExtensions());
        $twig->getEnvironment()->addGlobal(
            'attachment_max_mib',
            rtrim(rtrim(number_format($attachmentPolicy->maxBytes() / 1_048_576, 1, '.', ''), '0'), '.'),
        );

        $bridgeConfig = ChimePortBridgeConfig::resolve(fn(string $key): string => $this->env($key, ''));
        $chimePortConfigured = $bridgeConfig['enabled'];
        $chimePortDevices = null;
        $chimePortBridge = null;
        if ($chimePortConfigured) {
            $chimePortDevices = new ChimePortDeviceRepository(
                $db, $users, $bridgeConfig['token'],
            );
            $users->setNotificationDeviceRevoker(
                static function(int $userId) use ($chimePortDevices): void {
                    $chimePortDevices->revokeAll($userId);
                },
            );
            $chimePortBridge = new ChimePortPushBridge(
                new Client(),
                $bridgeConfig['url'],
                $bridgeConfig['token'],
            );
        }
        $authController = new AuthController($twig, $passwordAuthenticator, $sessions, $persistentLogin, $cookiePolicy, $rememberLifetime, $rememberCookieName, $translator, $chimePortDevices);
        $passwordRecoveryController = new PasswordRecoveryController($twig, $passwordRecovery, $translator);
        $publicController = new PublicController($twig);
        $registrationController = new RegistrationController($twig, $registration, $sessions, $registrationCaptcha, $translator, $registrationEnabled);
        $adminController = new AdminController($twig, $sessions, $users, $rememberTokens, $registration, $userBootstrap, $attachments, $projectAttachments, $attachmentStorage, $translator);
        $profileController = new ProfileController($twig, $sessions, $users, $preferences, $rememberTokens, $translator);
        $projectController = new ProjectController($twig, $sessions, $projects, $eventPublisher, $projectAttachments, $attachmentStorage, $tasks, $projectStatuses, $projectCustomFields, $teams, $discussions, $discussionReads, $translator);
        $projectStatusController = new ProjectStatusController($sessions, $projects, $projectStatuses, $translator);
        $projectCustomFieldController = new ProjectCustomFieldController($sessions, $projects, $projectCustomFields, $translator);
        $projectAttachmentController = new ProjectAttachmentController($sessions, $projects, $projectAttachments, $attachmentPolicy, $attachmentStorage, $translator);
        $teamController = new TeamController($twig, $sessions, $teams, $projects, $tasks, $projectStatuses, $teamInvitations, $teamInvitationDelivery, $users, $translator);
        $teamInvitationController = new TeamInvitationController($twig, $sessions, $teamInvitations, $translator);
        $dashboardController = new DashboardController($twig, $sessions, $tasks, $statuses, $projects, $teams, $dashboardTips, $translator, new \Tms\Domain\Dashboard\DashboardLayoutRepository($db));
        $taskController = new TaskController($twig, $sessions, $tasks, $eventPublisher, $checklists, $savedViews, $recurrences, $attachments, $statuses, $taskTypes, $customers, $projects, $projectStatuses, $projectCustomFields, $teams, $discussionReads, $discussions, $customFields, $customValues, $customValueCodec, $taskListSorter, $translator, $descriptionConverter);
        $taskDeleteController = new TaskDeleteController($sessions, $tasks, $eventPublisher, $attachments, $attachmentStorage);
        $taskBulkController = new TaskBulkController($sessions, $tasks, $eventPublisher, $attachments, $attachmentStorage, $translator, $statuses);
        $attachmentController = new AttachmentController($sessions, $tasks, $attachments, $attachmentPolicy, $attachmentStorage, $translator);
        $quickTaskController = new QuickTaskController($sessions, $tasks, $eventPublisher, $statuses, $projects, $projectStatuses, $descriptionConverter, $translator);
        $customerSearchController = new CustomerSearchController($sessions, $customers);
        $taskStatusController = new TaskStatusController($sessions, $tasks, $eventPublisher, $translator);
        $checklistController = new ChecklistController($sessions, $tasks, $checklists, $eventPublisher, $translator);
        $savedViewController = new SavedViewController($sessions, $savedViews, $savedViewQuery, $translator);
        $recurrenceController = new RecurrenceController($sessions, $tasks, $recurrences, $recurrenceSchedule, $statuses, $preferences, $translator);
        $activityController = new ActivityController($twig, $sessions, $activity, $tasks, $projects, $teams, $translator);
        $discussionController = new DiscussionController(
            $sessions,
            $discussions,
            $eventPublisher,
            $descriptionSanitizer,
            $translator,
        );
        $taskDiscussionController = new TaskDiscussionController(
            $twig,
            $sessions,
            $tasks,
            $projects,
            $teams,
            $discussions,
            $discussionReads,
            $translator,
        );
        $calendarController = new CalendarController($twig, $sessions, $tasks, $statuses, $taskTypes, $customers, $projects, $translator);
        $localeController = new LocaleController($translator);
        $metadataController = new MetadataController($twig, $sessions, $statuses, $taskTypes, $customers, $translator);
        $customFieldController = new CustomFieldController($twig, $sessions, $customFields, $translator);
        $statusDefaultsController = new StatusDefaultsController($sessions, $userBootstrap);
        $internalNotificationController = new InternalNotificationController(
            $twig,
            $sessions,
            $internalNotifications,
            $projects,
            $tasks,
            $translator,
        );
        $navigationAlertController = new NavigationAlertController(
            $sessions,
            $internalNotifications,
            $teamInvitations,
        );
        $webhookAdminController = new WebhookAdminController(
            $twig,
            $sessions,
            $webhookSubscriptions,
            $webhookDeliveries,
            $translator,
        );
        $chimePortPushController = null;
        $chimePortMobileController = null;
        $chimePortIdentityController = null;
        if ($chimePortConfigured) {
            $chimePortPushController = new ChimePortPushController(
                $sessions, $chimePortBridge, $chimePortDevices,
            );
            $chimePortMobileController = new ChimePortMobileController(
                $passwordAuthenticator,
                $chimePortBridge,
                $chimePortDevices,
                $db,
                $bridgeConfig['token'],
                $bridgeConfig['url'],
                $appUrl,
            );
            $chimePortIdentityController = new ChimePortIdentityController(
                $chimePortDevices, $sessions,
                $bridgeConfig['token'],
                $chimePortBridge,
            );
        }
        $notificationController = new NotificationSettingsController(
            $twig,
            $sessions,
            $notificationSettings,
            $telegramLinkTokens,
            $telegramSender,
            $translator,
            $telegramConfiguration,
            $appTimezone,
            $chimePortConfigured,
            $chimePortDevices,
        );
        $notificationAdminController = new NotificationAdminController(
            $twig,
            $sessions,
            $users,
            $smtpSettings,
            $emailSender,
            $telegramSystemSettings,
            $telegramConfiguration,
            $telegramSender,
            $notificationSecret,
            $translator,
            $appUrl,
        );
        $telegramUpdateHandler = new TelegramUpdateHandler(
            $notificationSettings,
            $telegramLinkTokens,
            $telegramSender,
            $translator,
        );
        $telegramWebhookController = new TelegramWebhookController(
            $telegramUpdateHandler,
            $telegramConfiguration,
        );
        $requireAuth = new RequireAuthMiddleware($sessions, $users, $chimePortDevices);
        $requireAdmin = new RequireAdminMiddleware($sessions, $app->getResponseFactory(), $translator);
        $sanitizeTaskDescription = new SanitizeTaskDescriptionMiddleware($descriptionSanitizer);

        $oauthServer = new \Tms\Domain\Mcp\OAuthServer($db, $appUrl);
        $oauth = $this->boolEnv('MCP_OAUTH_ENABLED', true) && $oauthServer->enabled() ? $oauthServer : null;
        $mcpTokens = new \Tms\Domain\Mcp\McpTokenRepository($db, $oauth?->resource);
        $mcpReferenceTools = new McpReferenceTools($projects, $statuses, $projectStatuses, $taskTypes, $customers, $customFields, $projectCustomFields);
        $mcpCollaborationTools = new McpCollaborationTools($db, $teams, $teamInvitations, $users, $teamInvitationDelivery, $projects, $tasks, $discussions, $discussionReads, $eventPublisher, $descriptionSanitizer, $attachments, $projectAttachments, $attachmentPolicy, $attachmentStorage);
        $mcpWorkspaceTools = new McpWorkspaceTools($projects, $tasks, $projectAttachments, $attachmentStorage, $eventPublisher, $savedViews, $savedViewQuery, $internalNotifications, $notificationSettings, $preferences, $userBootstrap, $appTimezone, $descriptionConverter);
        $mcpTools = new McpTools($tasks, $projects, $statuses, $projectStatuses, $checklists, $eventPublisher, $descriptionConverter, $appTimezone, $attachments, $attachmentStorage, $taskTypes, $customers, $teams, $customFields, $projectCustomFields, $customValues, $customValueCodec, $activity, $recurrences, $recurrenceSchedule, $preferences, $mcpReferenceTools, $mcpCollaborationTools, $mcpWorkspaceTools);
        $mcpController = new \Tms\Http\Controller\McpController($db, $mcpTokens, $mcpTools, $oauth);
        $app->map(['POST', 'GET', 'DELETE'], '/mcp', [$mcpController, 'handle']);
        if ($oauth !== null) {
            $oauthController = new \Tms\Http\Controller\OAuthController($oauth, $twig, $passwordAuthenticator, $sessions);
            $app->get('/.well-known/oauth-protected-resource', [$oauthController, 'resourceMetadata']);
            $app->get('/.well-known/oauth-protected-resource/mcp', [$oauthController, 'resourceMetadata']);
            $app->get('/.well-known/oauth-authorization-server', [$oauthController, 'metadata']);
            $app->get('/oauth/authorize', [$oauthController, 'authorize']);
            $app->post('/oauth/authorize', [$oauthController, 'decide']);
            $app->post('/oauth/register', [$oauthController, 'register']);
            $app->post('/oauth/token', [$oauthController, 'token']);
            $app->post('/oauth/revoke', [$oauthController, 'revoke']);
        }

        $app->get('/', static function (ServerRequestInterface $request, ResponseInterface $response) use ($sessions, $publicController): ResponseInterface {
            if ($sessions->isAuthenticated()) {
                return $response->withHeader('Location', '/dashboard')->withStatus(302);
            }
            return $publicController->home($request, $response);
        });
        $app->get('/health', static function (ServerRequestInterface $request, ResponseInterface $response) use ($db): ResponseInterface {
            try {
                $statement = $db->query('SELECT 1');
                if ($statement === false) {
                    throw new RuntimeException('Database health check failed.');
                }
                $statement->fetchColumn();
                $payload = '{"status":"ok"}';
                $status = 200;
            } catch (Throwable) {
                $payload = '{"status":"unhealthy"}';
                $status = 503;
            }
            $response->getBody()->write($payload);
            return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
        });

        $app->get('/first_steps', [$publicController, 'firstSteps']);
        $app->get('/first-steps', [$publicController, 'firstSteps']);
        $app->get('/privacy', [$publicController, 'privacy']);
        $app->get('/login', [$authController, 'showLogin']);
        $app->post('/login', [$authController, 'login']);
        $app->get('/register', [$registrationController, 'show']);
        $app->get('/captcha', [$registrationController, 'captcha']);
        $app->post('/register', [$registrationController, 'register']);
        $app->get('/register/success', [$registrationController, 'success']);
        $app->get('/verify-email', [$registrationController, 'verify']);
        $app->get('/forgot-password', [$passwordRecoveryController, 'showForgot']);
        $app->post('/forgot-password', [$passwordRecoveryController, 'request']);
        $app->get('/reset-password', [$passwordRecoveryController, 'showReset']);
        $app->post('/reset-password', [$passwordRecoveryController, 'reset']);
        $app->post('/logout', [$authController, 'logout'])->add($requireAuth);
        $app->post('/locale', [$localeController, 'switch']);

        $app->get('/dashboard', [$dashboardController, 'show'])->add($requireAuth);
        $app->post('/dashboard/layout', [$dashboardController, 'saveLayout'])->add($requireAuth);
        $app->get('/teams', [$teamController, 'index'])->add($requireAuth);
        $app->post('/teams', [$teamController, 'create'])->add($requireAuth);
        $app->get('/teams/{id:[0-9]+}', [$teamController, 'show'])->add($requireAuth);
        $app->get('/teams/{id:[0-9]+}/settings', [$teamController, 'settings'])->add($requireAuth);
        $app->get('/teams/{id:[0-9]+}/members', [$teamController, 'members'])->add($requireAuth);
        $app->post('/teams/{id:[0-9]+}', [$teamController, 'update'])->add($requireAuth);
        $app->post('/teams/{id:[0-9]+}/invitations', [$teamController, 'invite'])->add($requireAuth);
        $app->post('/teams/{id:[0-9]+}/invitations/{invitationId:[0-9]+}/revoke', [$teamController, 'revokeInvitation'])->add($requireAuth);
        $app->post('/teams/{id:[0-9]+}/members/{userId:[0-9]+}/role', [$teamController, 'changeRole'])->add($requireAuth);
        $app->post('/teams/{id:[0-9]+}/members/{userId:[0-9]+}/remove', [$teamController, 'removeMember'])->add($requireAuth);
        $app->post('/teams/{id:[0-9]+}/leave', [$teamController, 'leave'])->add($requireAuth);
        $app->post('/teams/{id:[0-9]+}/delete', [$teamController, 'delete'])->add($requireAuth);
        $app->get('/invitations', [$teamInvitationController, 'index'])->add($requireAuth);
        $app->post('/invitations/{id:[0-9]+}/accept', [$teamInvitationController, 'accept'])->add($requireAuth);
        $app->post('/invitations/{id:[0-9]+}/decline', [$teamInvitationController, 'decline'])->add($requireAuth);
        $app->get('/projects', [$projectController, 'index'])->add($requireAuth);
        $app->get('/projects/{id:[0-9]+}', [$projectController, 'show'])->add($requireAuth);
        $app->get('/projects/{id:[0-9]+}/settings', [$projectController, 'settings'])->add($requireAuth);
        $app->get('/projects/{id:[0-9]+}/statuses', [$projectController, 'statuses'])->add($requireAuth);
        $app->get('/projects/{id:[0-9]+}/fields', [$projectController, 'fields'])->add($requireAuth);
        $app->get('/projects/{id:[0-9]+}/files', [$projectController, 'files'])->add($requireAuth);
        $app->get('/projects/{id:[0-9]+}/discussion', [$projectController, 'discussion'])->add($requireAuth);
        $app->get('/projects/{id:[0-9]+}/activity', [$activityController, 'project'])->add($requireAuth);
        $app->post('/projects', [$projectController, 'create'])->add($requireAuth);
        $app->post('/projects/{id:[0-9]+}', [$projectController, 'update'])->add($requireAuth);
        $app->post('/projects/{id:[0-9]+}/delete', [$projectController, 'delete'])->add($requireAuth);
        $app->post('/projects/{projectId:[0-9]+}/statuses', [$projectStatusController, 'create'])->add($requireAuth);
        $app->post('/projects/{projectId:[0-9]+}/statuses/{statusId:[0-9]+}', [$projectStatusController, 'update'])->add($requireAuth);
        $app->post('/projects/{projectId:[0-9]+}/statuses/{statusId:[0-9]+}/default', [$projectStatusController, 'setDefault'])->add($requireAuth);
        $app->post('/projects/{projectId:[0-9]+}/statuses/{statusId:[0-9]+}/completion', [$projectStatusController, 'setCompletion'])->add($requireAuth);
        $app->post('/projects/{projectId:[0-9]+}/statuses/{statusId:[0-9]+}/move', [$projectStatusController, 'move'])->add($requireAuth);
        $app->post('/projects/{projectId:[0-9]+}/statuses/{statusId:[0-9]+}/delete', [$projectStatusController, 'delete'])->add($requireAuth);
        $app->post('/projects/{projectId:[0-9]+}/fields', [$projectCustomFieldController, 'create'])->add($requireAuth);
        $app->post('/projects/{projectId:[0-9]+}/fields/{fieldId:[0-9]+}', [$projectCustomFieldController, 'update'])->add($requireAuth);
        $app->post('/projects/{projectId:[0-9]+}/fields/{fieldId:[0-9]+}/move', [$projectCustomFieldController, 'move'])->add($requireAuth);
        $app->post('/projects/{projectId:[0-9]+}/fields/{fieldId:[0-9]+}/delete', [$projectCustomFieldController, 'delete'])->add($requireAuth);
        $app->post('/projects/{projectId:[0-9]+}/attachments', [$projectAttachmentController, 'upload'])->add($requireAuth);
        $app->get('/projects/{projectId:[0-9]+}/attachments/{attachmentId:[0-9]+}', [$projectAttachmentController, 'download'])->add($requireAuth);
        $app->post('/projects/{projectId:[0-9]+}/attachments/{attachmentId:[0-9]+}/delete', [$projectAttachmentController, 'delete'])->add($requireAuth);
        $app->post('/projects/{projectId:[0-9]+}/discussion', [$discussionController, 'createProject'])->add($requireAuth);
        $app->post('/projects/{projectId:[0-9]+}/discussion/{commentId:[0-9]+}/reply', [$discussionController, 'replyProject'])->add($requireAuth);
        $app->post('/projects/{projectId:[0-9]+}/discussion/{commentId:[0-9]+}', [$discussionController, 'updateProject'])->add($requireAuth);
        $app->post('/projects/{projectId:[0-9]+}/discussion/{commentId:[0-9]+}/delete', [$discussionController, 'deleteProject'])->add($requireAuth);
        $app->get('/tasks', [$taskController, 'index'])->add($requireAuth);
        $app->post('/tasks/views', [$savedViewController, 'create'])->add($requireAuth);
        $app->get('/tasks/views/{id:[0-9]+}', [$savedViewController, 'apply'])->add($requireAuth);
        $app->post('/tasks/views/{id:[0-9]+}/default', [$savedViewController, 'setDefault'])->add($requireAuth);
        $app->post('/tasks/views/{id:[0-9]+}/delete', [$savedViewController, 'delete'])->add($requireAuth);
        $app->get('/tasks/new', [$taskController, 'new'])->add($requireAuth);
        $app->post('/tasks', [$taskController, 'create'])->add($sanitizeTaskDescription)->add($requireAuth);
        $app->post('/tasks/quick-add', [$quickTaskController, 'create'])->add($requireAuth);
        $app->get('/api/tasks/{id:[0-9]+}', [$taskController, 'showJson'])->add($requireAuth);
        $app->get('/api/task-statuses', [$taskController, 'statusOptionsJson'])->add($requireAuth);
        $app->get('/api/task-custom-fields', [$taskController, 'customFieldsFragment'])->add($requireAuth);
        $app->get('/api/task-assignees', [$taskController, 'assigneeOptionsJson'])->add($requireAuth);
        $app->post('/api/tasks/{id:[0-9]+}/quick-edit', [$taskController, 'quickUpdate'])->add($sanitizeTaskDescription)->add($requireAuth);
        $app->get('/tasks/{id:[0-9]+}', [$taskController, 'show'])->add($requireAuth);
        $app->get('/tasks/{id:[0-9]+}/edit', [$taskController, 'edit'])->add($requireAuth);
        $app->get('/tasks/{id:[0-9]+}/history', [$activityController, 'task'])->add($requireAuth);
        $app->post('/tasks/{id:[0-9]+}/recurrence', [$recurrenceController, 'save'])->add($requireAuth);
        $app->post('/tasks/{id:[0-9]+}/recurrence/delete', [$recurrenceController, 'delete'])->add($requireAuth);
        $app->post('/tasks/{taskId:[0-9]+}/checklist', [$checklistController, 'create'])->add($requireAuth);
        $app->post('/tasks/{taskId:[0-9]+}/checklist/{itemId:[0-9]+}', [$checklistController, 'update'])->add($requireAuth);
        $app->post('/tasks/{taskId:[0-9]+}/checklist/{itemId:[0-9]+}/toggle', [$checklistController, 'toggle'])->add($requireAuth);
        $app->post('/tasks/{taskId:[0-9]+}/checklist/{itemId:[0-9]+}/move', [$checklistController, 'move'])->add($requireAuth);
        $app->post('/tasks/{taskId:[0-9]+}/checklist/{itemId:[0-9]+}/delete', [$checklistController, 'delete'])->add($requireAuth);
        $app->get('/tasks/{id:[0-9]+}/discussion', [$taskDiscussionController, 'show'])->add($requireAuth);
        $app->post('/tasks/{id:[0-9]+}', [$taskController, 'update'])->add($sanitizeTaskDescription)->add($requireAuth);
        $app->post('/tasks/{id:[0-9]+}/delete', [$taskDeleteController, 'delete'])->add($requireAuth);
        $app->post('/tasks/bulk', [$taskBulkController, 'apply'])->add($requireAuth);
        $app->post('/tasks/{id:[0-9]+}/status', [$taskStatusController, 'move'])->add($requireAuth);
        $app->post('/tasks/{taskId:[0-9]+}/attachments', [$attachmentController, 'upload'])->add($requireAuth);
        $app->get('/tasks/{taskId:[0-9]+}/attachments/{attachmentId:[0-9]+}', [$attachmentController, 'download'])->add($requireAuth);
        $app->post('/tasks/{taskId:[0-9]+}/attachments/{attachmentId:[0-9]+}/delete', [$attachmentController, 'delete'])->add($requireAuth);
        $app->post('/tasks/{taskId:[0-9]+}/discussion', [$discussionController, 'createTask'])->add($requireAuth);
        $app->post('/tasks/{taskId:[0-9]+}/discussion/{commentId:[0-9]+}/reply', [$discussionController, 'replyTask'])->add($requireAuth);
        $app->post('/tasks/{taskId:[0-9]+}/discussion/{commentId:[0-9]+}', [$discussionController, 'updateTask'])->add($requireAuth);
        $app->post('/tasks/{taskId:[0-9]+}/discussion/{commentId:[0-9]+}/delete', [$discussionController, 'deleteTask'])->add($requireAuth);
        $app->get('/api/customers/search', [$customerSearchController, 'search'])->add($requireAuth);
        $app->get('/api/navigation-alerts', [$navigationAlertController, 'counts'])->add($requireAuth);
        $app->get('/board', [$taskController, 'board'])->add($requireAuth);
        $app->get('/calendar', [$calendarController, 'show'])->add($requireAuth);

        $app->get('/metadata', [$metadataController, 'index'])->add($requireAuth);
        $app->post('/metadata/statuses', [$metadataController, 'createStatus'])->add($requireAuth);
        $app->post('/metadata/statuses/restore-defaults', [$statusDefaultsController, 'restore'])->add($requireAuth);
        $app->post('/metadata/statuses/{id:[0-9]+}', [$metadataController, 'updateStatus'])->add($requireAuth);
        $app->post('/metadata/statuses/{id:[0-9]+}/default', [$metadataController, 'setDefaultStatus'])->add($requireAuth);
        $app->post('/metadata/statuses/{id:[0-9]+}/completion', [$metadataController, 'setCompletionStatus'])->add($requireAuth);
        $app->post('/metadata/statuses/{id:[0-9]+}/move', [$metadataController, 'moveStatus'])->add($requireAuth);
        $app->post('/metadata/statuses/{id:[0-9]+}/delete', [$metadataController, 'deleteStatus'])->add($requireAuth);
        $app->post('/metadata/types', [$metadataController, 'createType'])->add($requireAuth);
        $app->post('/metadata/types/{id:[0-9]+}', [$metadataController, 'updateType'])->add($requireAuth);
        $app->post('/metadata/types/{id:[0-9]+}/move', [$metadataController, 'moveType'])->add($requireAuth);
        $app->post('/metadata/types/{id:[0-9]+}/delete', [$metadataController, 'deleteType'])->add($requireAuth);
        $app->post('/metadata/customers', [$metadataController, 'createCustomer'])->add($requireAuth);
        $app->post('/metadata/customers/{id:[0-9]+}', [$metadataController, 'updateCustomer'])->add($requireAuth);
        $app->post('/metadata/customers/{id:[0-9]+}/delete', [$metadataController, 'deleteCustomer'])->add($requireAuth);

        $app->get('/custom-fields', [$customFieldController, 'index'])->add($requireAuth);
        $app->post('/custom-fields', [$customFieldController, 'create'])->add($requireAuth);
        $app->post('/custom-fields/{id:[0-9]+}', [$customFieldController, 'update'])->add($requireAuth);
        $app->post('/custom-fields/{id:[0-9]+}/move', [$customFieldController, 'move'])->add($requireAuth);
        $app->post('/custom-fields/{id:[0-9]+}/delete', [$customFieldController, 'delete'])->add($requireAuth);

        $app->get('/notifications', [$internalNotificationController, 'index'])->add($requireAuth);
        $app->get('/notifications/{id:[0-9]+}/open', [$internalNotificationController, 'open'])->add($requireAuth);
        $app->post('/notifications/read-all', [$internalNotificationController, 'markAllRead'])->add($requireAuth);
        $mcpSettings = new \Tms\Http\Controller\McpSettingsController($twig, $sessions, $users, $mcpTokens, $translator, rtrim($appUrl, '/') . '/mcp');
        $app->get('/settings/mcp', [$mcpSettings, 'show'])->add($requireAuth);
        $app->post('/settings/mcp', [$mcpSettings, 'issue'])->add($requireAuth);
        $app->post('/settings/mcp/{id:[0-9]+}/revoke', [$mcpSettings, 'revoke'])->add($requireAuth);
        $app->get('/settings/profile', [$profileController, 'show'])->add($requireAuth);
        $app->post('/settings/profile', [$profileController, 'save'])->add($requireAuth);
        $app->get('/settings/notifications', [$notificationController, 'show'])->add($requireAuth);
        $app->post('/settings/notifications', [$notificationController, 'save'])->add($requireAuth);
        if ($chimePortPushController !== null) {
            $app->get('/api/notifications/push/config', [$chimePortPushController, 'config'])->add($requireAuth);
            $app->get('/api/notifications/push/state', [$chimePortPushController, 'state'])->add($requireAuth);
            $app->post('/api/notifications/push/subscription', [$chimePortPushController, 'subscribe'])->add($requireAuth);
            $app->delete('/api/notifications/push/subscription', [$chimePortPushController, 'unsubscribe'])->add($requireAuth);
        }
        if ($chimePortMobileController !== null) {
            $app->get('/.well-known/chimeport.json', [$chimePortMobileController, 'discovery']);
            $app->post('/api/notifications/mobile/login', [$chimePortMobileController, 'login']);
        }
        if ($chimePortIdentityController !== null) {
            $app->post('/api/notifications/chimeport/introspect', [$chimePortIdentityController, 'introspect']);
            $app->post('/settings/notifications/devices/{device:[a-f0-9]{32}}/revoke',
                [$chimePortIdentityController, 'revoke'])->add($requireAuth);
            $app->post('/settings/notifications/devices/revoke-all',
                [$chimePortIdentityController, 'revokeAll'])->add($requireAuth);
        }
        $app->post('/settings/notifications/telegram-link', [$notificationController, 'generateTelegramLink'])->add($requireAuth);
        $app->post('/settings/notifications/telegram-test', [$notificationController, 'testTelegram'])->add($requireAuth);
        $app->post('/settings/notifications/telegram-disconnect', [$notificationController, 'disconnectTelegram'])->add($requireAuth);
        $app->get('/admin', [$adminController, 'dashboard'])->add($requireAdmin)->add($requireAuth);
        $app->get('/admin/users', [$adminController, 'users'])->add($requireAdmin)->add($requireAuth);
        $app->get('/admin/users/new', [$adminController, 'newUser'])->add($requireAdmin)->add($requireAuth);
        $app->post('/admin/users/new', [$adminController, 'createUser'])->add($requireAdmin)->add($requireAuth);
        $app->get('/api/admin/users/{id:[0-9]+}', [$adminController, 'detailsJson'])->add($requireAdmin)->add($requireAuth);
        $app->get('/admin/pending-users', [$adminController, 'pending'])->add($requireAdmin)->add($requireAuth);
        $app->get('/admin/users/{id:[0-9]+}/edit', [$adminController, 'edit'])->add($requireAdmin)->add($requireAuth);
        $app->post('/admin/users/{id:[0-9]+}/edit', [$adminController, 'save'])->add($requireAdmin)->add($requireAuth);
        $app->post('/admin/users/{id:[0-9]+}/approve', [$adminController, 'approve'])->add($requireAdmin)->add($requireAuth);
        $app->post('/admin/users/{id:[0-9]+}/verify-email', [$adminController, 'verifyEmail'])->add($requireAdmin)->add($requireAuth);
        $app->post('/admin/users/{id:[0-9]+}/resend-verification', [$adminController, 'resendVerification'])->add($requireAdmin)->add($requireAuth);
        $app->post('/admin/users/{id:[0-9]+}/delete', [$adminController, 'delete'])->add($requireAdmin)->add($requireAuth);
        $app->post('/admin/users/{id:[0-9]+}/impersonate', [$adminController, 'impersonate'])->add($requireAdmin)->add($requireAuth);
        $app->post('/admin/stop-impersonation', [$adminController, 'stopImpersonation'])->add($requireAuth);
        $app->get('/admin/webhooks', [$webhookAdminController, 'index'])->add($requireAdmin)->add($requireAuth);
        $app->post('/admin/webhooks', [$webhookAdminController, 'create'])->add($requireAdmin)->add($requireAuth);
        $app->post('/admin/webhooks/{id:[0-9]+}', [$webhookAdminController, 'update'])->add($requireAdmin)->add($requireAuth);
        $app->post('/admin/webhooks/{id:[0-9]+}/rotate-secret', [$webhookAdminController, 'rotateSecret'])->add($requireAdmin)->add($requireAuth);
        $app->post('/admin/webhooks/{id:[0-9]+}/delete', [$webhookAdminController, 'delete'])->add($requireAdmin)->add($requireAuth);
        $app->post('/admin/webhooks/deliveries/{id:[0-9]+}/retry', [$webhookAdminController, 'retryDelivery'])->add($requireAdmin)->add($requireAuth);
        $app->get('/admin/notifications', [$notificationAdminController, 'show'])->add($requireAdmin)->add($requireAuth);
        $app->post('/admin/notifications/smtp', [$notificationAdminController, 'saveSmtp'])->add($requireAdmin)->add($requireAuth);
        $app->post('/admin/notifications/smtp-test', [$notificationAdminController, 'testEmail'])->add($requireAdmin)->add($requireAuth);
        $app->post('/admin/notifications/telegram', [$notificationAdminController, 'saveTelegram'])->add($requireAdmin)->add($requireAuth);
        $app->post('/admin/notifications/telegram-test', [$notificationAdminController, 'testTelegram'])->add($requireAdmin)->add($requireAuth);
        $app->post('/admin/notifications/telegram-delivery', [$notificationAdminController, 'saveTelegramDelivery'])->add($requireAdmin)->add($requireAuth);
        $app->post('/admin/notifications/telegram-webhook', [$notificationAdminController, 'setupTelegramWebhook'])->add($requireAdmin)->add($requireAuth);
        $app->post('/telegram/webhook', [$telegramWebhookController, 'handle']);

        $app->add(new CsrfMiddleware($app->getResponseFactory(), $translator, ['/telegram/webhook', '/api/notifications/mobile/login', '/api/notifications/chimeport/introspect', '/mcp', '/oauth/register', '/oauth/token', '/oauth/revoke']));
        $app->add(TwigMiddleware::create($app, $twig));
        $app->add(new UserTimezoneMiddleware($sessions, $preferences, $appTimezone));
        $app->add(new UserActivityMiddleware($sessions, $users));
        $app->add(new PersistentLoginMiddleware($sessions, $persistentLogin, $users, $cookiePolicy, $rememberLifetime, $rememberCookieName));
        $app->addBodyParsingMiddleware();
        $app->addRoutingMiddleware();
        $app->addErrorMiddleware($debug, true, true);
        $app->run();
    }

    private function configureTimezone(string $timezone): string
    {
        try {
            $zone = new DateTimeZone($timezone);
        } catch (Throwable $exception) {
            throw new RuntimeException('APP_TIMEZONE must be a valid PHP/IANA timezone.', 0, $exception);
        }
        if (!date_default_timezone_set($zone->getName())) {
            throw new RuntimeException('Unable to configure APP_TIMEZONE.');
        }
        return (new DateTimeImmutable('now', $zone))->format('P');
    }

    private function configureDatabaseTimezone(PDO $db, string $timezoneOffset): void
    {
        if (preg_match('/^[+-](?:0\d|1[0-4]):[0-5]\d$/D', $timezoneOffset) !== 1) {
            throw new RuntimeException('Unable to derive a valid database timezone offset.');
        }
        $quoted = $db->quote($timezoneOffset);
        if ($quoted === false || $db->exec('SET time_zone = ' . $quoted) === false) {
            throw new RuntimeException('Unable to configure the database session timezone.');
        }
    }

    private function startSession(bool $secure, string $sameSite): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_httponly', '1');
        session_name($this->env('SESSION_NAME', 'tms_session'));
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => $sameSite]);
        if (!session_start()) {
            throw new RuntimeException('Unable to start PHP session.');
        }
    }

    private function requiredEnv(string $name): string
    {
        $value = $this->env($name, '');
        if ($value === '') {
            throw new RuntimeException(sprintf('Required environment variable %s is not set.', $name));
        }
        return $value;
    }

    private function positiveIntEnv(string $name, int $default): int
    {
        $raw = $this->env($name, (string) $default);
        if (!ctype_digit($raw) || (int) $raw < 1) {
            throw new RuntimeException(sprintf('%s must be a positive integer.', $name));
        }
        return (int) $raw;
    }

    private function env(string $name, string $default): string
    {
        $value = getenv($name);
        if ($value === false) {
            $value = $_ENV[$name] ?? $_SERVER[$name] ?? $default;
        }
        return is_string($value) ? $value : $default;
    }

    private function boolEnv(string $name, bool $default): bool
    {
        $value = strtolower($this->env($name, $default ? 'true' : 'false'));
        return in_array($value, ['1', 'true', 'yes', 'on'], true);
    }
}
