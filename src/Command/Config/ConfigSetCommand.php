<?php

declare(strict_types=1);

namespace App\Command\Config;

use App\Command\AbstractPleadCommand;
use App\Config\ConfigFile;
use App\Template\TemplateUrls;
use App\Util\LanguageSelection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'config:set', description: 'Set a configuration key in the user config file')]
final class ConfigSetCommand extends AbstractPleadCommand
{
    private const WRITABLE_KEYS = [
        'servers.0.host',
        'servers.0.secret_key',
        'servers.0.login',
        'servers.0.password',
        'default_server',
        'watch.interval',
        'watch.inbox.paths.root',
        'watch.inbox.paths.processed',
        'watch.inbox.paths.failed',
        'watch.inbox.template',
        'watch.inbox.translations',
        'watch.inbox.domain',
        'watch.inbox.timezone',
        'watch.inbox.data_file',
        'watch.inbox.language',
        'watch.inbox.subject',
        'watch.inbox.format',
        'template.paths.auto_reply',
        'template.paths.translations',
        'template.urls.logo',
        'template.organization',
        'template.language',
        'log_level',
    ];

    protected function configure(): void
    {
        $this
            ->addArgument('key', InputArgument::REQUIRED, 'Dotted configuration key (mail.group entries are edited via config:edit)')
            ->addArgument('value', InputArgument::REQUIRED, 'Value to store')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $key = (string) $input->getArgument('key');
        $value = (string) $input->getArgument('value');

        // Allow any servers.<index>.<field> key, not just the literal first
        // server - the whitelist above only demonstrates the common case.
        if (!in_array($key, self::WRITABLE_KEYS, true) && !$this->isServerKey($key) && !$this->isTemplateUrlKey($key)) {
            $output->writeln(sprintf(
                '<error>Key "%s" is not writable. Valid keys: %s</error>',
                $key,
                implode(', ', self::WRITABLE_KEYS),
            ));

            return self::FAILURE;
        }

        $typed = $this->coerce($key, $value, $output);
        if (null === $typed) {
            return self::FAILURE;
        }

        $paths = $this->context()->paths;
        $target = ConfigFile::targetFile($paths->configPaths());

        $raw = ConfigFile::read($target);

        self::nestedSet($raw, $key, $typed);

        ConfigFile::write($target, $raw);

        $display = is_array($typed) ? implode(', ', $typed) : (string) $typed;
        $output->writeln(sprintf('<info>%s</info> = <info>%s</info> written to %s', $key, $display, $target));

        return self::SUCCESS;
    }

    /**
     * config:set receives raw strings; integer-typed keys must be stored as
     * ints or the next config load fails the schema validation.
     *
     * @return null|int|list<string>|string
     */
    private function coerce(string $key, string $value, OutputInterface $output): array|int|string|null
    {
        if ('watch.interval' === $key) {
            if (!ctype_digit($value) || 0 === (int) $value) {
                $output->writeln('<error>watch.interval must be a positive integer.</error>');

                return null;
            }

            return (int) $value;
        }

        if (in_array($key, ['watch.inbox.language', 'template.language'], true)) {
            if (!LanguageSelection::isValid($value)) {
                $output->writeln('<error>The language value must be one code or a comma-separated list of codes.</error>');

                return null;
            }

            $languages = LanguageSelection::normalize($value);
            if ([] === $languages) {
                $output->writeln('<error>The language value must contain at least one language code.</error>');

                return null;
            }

            return 1 === count($languages) ? $languages[0] : $languages;
        }

        return $value;
    }

    /**
     * @param array<string, mixed>         $raw
     * @param null|int|list<string>|string $value
     */
    private static function nestedSet(array &$raw, string $key, array|int|string|null $value): void
    {
        $segments = explode('.', $key);
        $current = &$raw;
        foreach ($segments as $segment) {
            $current = &$current[$segment];
        }
        $current = $value;
    }

    private function isServerKey(string $key): bool
    {
        return 1 === preg_match('/^servers\.\d+\.(host|secret_key|login|password)$/', $key);
    }

    private function isTemplateUrlKey(string $key): bool
    {
        $prefix = 'template.urls.';
        if (!str_starts_with($key, $prefix)) {
            return false;
        }

        return TemplateUrls::isAllowed(substr($key, strlen($prefix)));
    }
}
