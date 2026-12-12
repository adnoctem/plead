<?php

declare(strict_types=1);

namespace App\Application;

use App\Config\ConfigLoader;
use App\Config\PathProvider\PathProviderInterface;
use App\Database\Connection;
use App\Gateway\PleskEndpoint;
use App\Gateway\PleskMailGateway;
use App\Gateway\PleskRestGateway;
use App\Gateway\PleskXmlClient;
use App\Inbox\InboxExpiry;
use App\Inbox\InboxProcessor;
use App\Inbox\InboxSettings;
use App\Logging\ContextInterpolatingFormatter;
use App\Reconciler\AutoReplyReconciler;
use App\Reconciler\MailAliasReconciler;
use App\Reconciler\MailGroupReconciler;
use App\Repository\AutoReplyRepository;
use App\Repository\MailAddressRepository;
use App\Repository\MailAliasRepository;
use App\Repository\MailGroupRepository;
use App\Repository\SyncLogRepository;
use App\Rule\AutoReplyRuleEngine;
use App\Rule\GroupRuleEngine;
use App\Template\AutoReplyRenderer;
use App\Template\MjmlConverter;
use App\Util\LanguageSelection;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class RuntimeContext
{
    /** @var null|array<string, mixed> */
    private ?array $config = null;
    private ?ConfigLoader $configLoader = null;
    private ?Connection $connection = null;
    private ?AutoReplyRepository $autoReplyRepository = null;
    private ?MailGroupRepository $mailGroupRepository = null;
    private ?MailAliasRepository $mailAliasRepository = null;
    private ?MailAddressRepository $mailAddressRepository = null;
    private ?SyncLogRepository $syncLogRepository = null;
    private ?PleskMailGateway $gateway = null;
    private ?PleskRestGateway $restGateway = null;
    private ?AutoReplyReconciler $reconciler = null;
    private ?MailGroupReconciler $reconcilerMail = null;
    private ?MailAliasReconciler $reconcilerAlias = null;
    private ?GroupRuleEngine $groupRuleEngine = null;
    private ?AutoReplyRuleEngine $autoReplyRuleEngine = null;
    private ?AutoReplyRenderer $renderer = null;
    private ?InboxProcessor $inboxProcessor = null;
    private ?InboxExpiry $inboxExpiry = null;
    private ?LoggerInterface $logger = null;
    private ?MjmlConverter $mjmlConverter = null;

    public function __construct(
        public readonly PathProviderInterface $paths,
        private readonly ?string $explicitConfigPath,
        private readonly bool $dryRun,
        private readonly ?string $logLevelOption,
        private readonly int $verbosity,
        private readonly ?string $serverOption = null,
        private readonly bool $writeConfig = false,
        ?PleskMailGateway $gateway = null,
        ?PleskRestGateway $restGateway = null,
        ?AutoReplyRepository $autoReplyRepository = null,
        ?MailGroupRepository $mailGroupRepository = null,
        ?MailAliasRepository $mailAliasRepository = null,
        ?MailAddressRepository $mailAddressRepository = null,
        ?SyncLogRepository $syncLogRepository = null,
        ?Connection $connection = null,
        ?LoggerInterface $logger = null,
        ?MjmlConverter $mjmlConverter = null,
    ) {
        $this->gateway = $gateway;
        $this->restGateway = $restGateway;
        $this->autoReplyRepository = $autoReplyRepository;
        $this->mailGroupRepository = $mailGroupRepository;
        $this->mailAliasRepository = $mailAliasRepository;
        $this->mailAddressRepository = $mailAddressRepository;
        $this->syncLogRepository = $syncLogRepository;
        $this->connection = $connection;
        $this->logger = $logger;
        $this->mjmlConverter = $mjmlConverter;
    }

    public function configLoader(): ConfigLoader
    {
        return $this->configLoader ??= new ConfigLoader($this->paths);
    }

    /** @return array<string, mixed> */
    public function config(): array
    {
        return $this->config ??= $this->configLoader()->load($this->explicitConfigPath, $this->serverOption);
    }

    /**
     * Drop config-derived state so a long-running watcher picks up edits to
     * mail.group, mail.autoresponder, watch.inbox or the templates on its next
     * pass. Server selection and the SQLite connection stay fixed for the
     * lifetime of the process.
     */
    public function reloadConfig(): void
    {
        $this->config = null;
        $this->inboxProcessor = null;
        $this->inboxExpiry = null;
        $this->renderer = null;
        $this->autoReplyRuleEngine = null;
    }

    /** The host of the server selected via --server/PLEAD_SERVER (first by default). */
    public function serverHost(): string
    {
        return (string) $this->config()['server']['host'];
    }

    public function databaseFile(): string
    {
        return $this->paths->dataDir().'/plead.sqlite';
    }

    public function connection(): Connection
    {
        return $this->connection ??= new Connection($this->databaseFile());
    }

    public function autoReplyRepository(): AutoReplyRepository
    {
        return $this->autoReplyRepository ??= new AutoReplyRepository($this->connection(), $this->serverHost());
    }

    public function mailGroupRepository(): MailGroupRepository
    {
        return $this->mailGroupRepository ??= new MailGroupRepository($this->connection(), $this->serverHost());
    }

    public function mailAliasRepository(): MailAliasRepository
    {
        return $this->mailAliasRepository ??= new MailAliasRepository($this->connection(), $this->serverHost());
    }

    public function mailAddressRepository(): MailAddressRepository
    {
        return $this->mailAddressRepository ??= new MailAddressRepository($this->connection(), $this->serverHost());
    }

    public function syncLogRepository(): SyncLogRepository
    {
        return $this->syncLogRepository ??= new SyncLogRepository($this->connection(), $this->serverHost());
    }

    public function gateway(): PleskMailGateway
    {
        return $this->gateway ??= new PleskMailGateway(
            $this->pleskClient(),
            $this->dryRun,
            $this->logger(),
        );
    }

    public function restGateway(): PleskRestGateway
    {
        if (null === $this->restGateway) {
            [$host, $port, $protocol, $secretKey] = $this->pleskEndpoint();
            $this->restGateway = new PleskRestGateway($host, $port, $protocol, $secretKey, $this->dryRun, $this->logger());
        }

        return $this->restGateway;
    }

    public function reconciler(): AutoReplyReconciler
    {
        return $this->reconciler ??= new AutoReplyReconciler(
            $this->autoReplyRepository(),
            $this->syncLogRepository(),
            $this->gateway(),
            $this->logger(),
            $this->dryRun,
        );
    }

    public function reconcilerMail(): MailGroupReconciler
    {
        return $this->reconcilerMail ??= new MailGroupReconciler(
            $this->mailGroupRepository(),
            $this->syncLogRepository(),
            $this->gateway(),
            $this->logger(),
            $this->dryRun,
        );
    }

    public function reconcilerAlias(): MailAliasReconciler
    {
        return $this->reconcilerAlias ??= new MailAliasReconciler(
            $this->mailAliasRepository(),
            $this->syncLogRepository(),
            $this->gateway(),
            $this->logger(),
            $this->dryRun,
        );
    }

    public function groupRuleEngine(): GroupRuleEngine
    {
        return $this->groupRuleEngine ??= new GroupRuleEngine(
            $this->mailGroupRepository(),
            $this->syncLogRepository(),
            $this->gateway(),
            $this->logger(),
            $this->dryRun,
        );
    }

    public function autoReplyRuleEngine(): AutoReplyRuleEngine
    {
        return $this->autoReplyRuleEngine ??= new AutoReplyRuleEngine(
            $this->autoReplyRepository(),
            $this->syncLogRepository(),
            $this->renderer(),
            $this->logger(),
            $this->dryRun,
        );
    }

    /**
     * The inbox processor, or null when `watch.inbox.paths.root` is not configured.
     */
    public function inboxProcessor(): ?InboxProcessor
    {
        if (null !== $this->inboxProcessor) {
            return $this->inboxProcessor;
        }

        $settings = InboxSettings::fromConfig($this->config());
        if (null === $settings) {
            return null;
        }

        $renderer = null === $settings->template && null === $settings->translations
            ? $this->renderer()
            : $this->renderer($settings->template, $settings->translations);

        return $this->inboxProcessor = new InboxProcessor(
            $settings,
            $this->autoReplyRepository(),
            $this->mailGroupRepository(),
            $this->reconcilerMail(),
            $this->syncLogRepository(),
            $this->gateway(),
            $renderer,
            $this->logger(),
            $this->dryRun,
        );
    }

    /** Expires ended inbox absences (deputy forwardings); always available. */
    public function inboxExpiry(): InboxExpiry
    {
        return $this->inboxExpiry ??= new InboxExpiry(
            $this->autoReplyRepository(),
            $this->mailGroupRepository(),
            $this->syncLogRepository(),
            $this->logger(),
            $this->dryRun,
        );
    }

    public function renderer(?string $templateOverride = null, ?string $translationsOverride = null): AutoReplyRenderer
    {
        $urls = $this->templateUrls();
        $logoUrl = $urls['logo'] ?? null;
        $organization = $this->templateOrganization();
        $departments = $this->templateDepartments();
        $languages = $this->templateLanguages();

        if (null === $templateOverride && null === $translationsOverride) {
            return $this->renderer ??= new AutoReplyRenderer(
                $this->templatePath(),
                $this->translationsPath(),
                $logoUrl,
                $this->mjmlConverter,
                $urls,
                $organization,
                $departments,
                $languages,
            );
        }

        // Per-invocation/inbox override: resolve the template like the
        // configured one and build a fresh renderer sharing the logo, URLs,
        // organization, departments and MJML converter settings.
        return new AutoReplyRenderer(
            null === $templateOverride ? $this->templatePath() : $this->resolveTemplatePath($templateOverride),
            null === $translationsOverride
                ? $this->translationsPath()
                : $this->resolveTranslationsPath($translationsOverride),
            $logoUrl,
            $this->mjmlConverter,
            $urls,
            $organization,
            $departments,
            $languages,
        );
    }

    public function logger(): LoggerInterface
    {
        return $this->logger ??= new Logger('plead', [
            new StreamHandler($this->paths->logFile(), $this->logLevel())
                ->setFormatter(new ContextInterpolatingFormatter()),
        ]);
    }

    public function dryRun(): bool
    {
        return $this->dryRun;
    }

    /** Whether --write-config asked to persist changes to the config file. */
    public function writeConfig(): bool
    {
        return $this->writeConfig;
    }

    public function logLevel(): Level
    {
        $level = $this->logLevelOption;
        if (null === $level || $this->verbosity >= OutputInterface::VERBOSITY_VERBOSE) {
            if ($this->verbosity >= OutputInterface::VERBOSITY_VERBOSE) {
                return Level::Debug;
            }

            try {
                $level = (string) $this->config()['log_level'];
            } catch (\Throwable) {
                $level = 'info';
            }
        }

        try {
            return Level::fromName(strtoupper($level));
        } catch (\Throwable) {
            return Level::Info;
        }
    }

    /** @return array{0: string, 1: int, 2: string, 3: string} host, port, protocol, secret key */
    private function pleskEndpoint(): array
    {
        $config = $this->config();
        $endpoint = PleskEndpoint::fromConfig((string) $config['plesk']['host']);

        $secretKey = (string) ($config['plesk']['secret_key'] ?? '');
        if ('' === $secretKey) {
            throw new \RuntimeException(
                'The REST gateway requires plesk.secret_key (Basic credentials are not supported for REST calls).',
            );
        }

        return [$endpoint->host, $endpoint->port, $endpoint->protocol, $secretKey];
    }

    private function pleskClient(): PleskXmlClient
    {
        $config = $this->config();
        $endpoint = PleskEndpoint::fromConfig((string) $config['plesk']['host']);
        $headers = ['Content-Type: text/xml'];
        if (!empty($config['plesk']['secret_key'])) {
            $headers[] = 'KEY: '.$config['plesk']['secret_key'];
        } elseif (!empty($config['plesk']['login']) && !empty($config['plesk']['password'])) {
            $headers[] = 'HTTP_AUTH_LOGIN: '.$config['plesk']['login'];
            $headers[] = 'HTTP_AUTH_PASSWD: '.$config['plesk']['password'];
        } else {
            throw new \RuntimeException(
                'No Plesk authentication configured. Set plesk.secret_key or plesk.login with plesk.password.',
            );
        }

        return new PleskXmlClient($endpoint, $headers);
    }

    /** @return array<string, string> */
    private function templateUrls(): array
    {
        $configured = $this->config()['template']['urls'] ?? [];
        if (!is_array($configured)) {
            return [];
        }

        return array_filter($configured, static fn (mixed $url): bool => is_string($url));
    }

    private function templateOrganization(): ?string
    {
        $configured = trim((string) ($this->config()['template']['organization'] ?? ''));

        return '' === $configured ? null : $configured;
    }

    /** @return list<array<string, string>> */
    private function templateDepartments(): array
    {
        $configured = $this->config()['template']['departments'] ?? [];

        return is_array($configured) ? array_values($configured) : [];
    }

    /** @return list<string> */
    private function templateLanguages(): array
    {
        return LanguageSelection::normalize($this->config()['template']['language'] ?? null);
    }

    private function templatePath(): string
    {
        return $this->resolveTemplatePath($this->config()['template']['paths']['auto_reply']);
    }

    private function resolveTemplatePath(string $configured): string
    {
        if (is_file($configured)) {
            return $configured;
        }

        $absolute = dirname(__DIR__, 2).'/'.$configured;

        return is_file($absolute) ? $absolute : $configured;
    }

    /**
     * The translation catalog directory (autoresponder.{locale}.yaml), or
     * null when nothing is resolvable - the template defaults then carry the
     * text.
     */
    private function translationsPath(): ?string
    {
        return $this->resolveTranslationsPath($this->config()['template']['paths']['translations']);
    }

    private function resolveTranslationsPath(string $configured): ?string
    {
        if (is_dir($configured)) {
            return $configured;
        }

        $absolute = dirname(__DIR__, 2).'/'.$configured;

        return is_dir($absolute) ? $absolute : null;
    }
}
