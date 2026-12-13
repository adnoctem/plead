<?php

declare(strict_types=1);

namespace App\Template;

use App\Util\LanguageSelection;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Renders autoresponder templates. The sentences live in
 * resources/translations/autoresponder.{locale}.yaml catalogs; a render can
 * contain one language or an ordered list of languages. 'de' is the fallback
 * locale, so a missing entry never leaks a raw key and never fails a render.
 */
final class AutoReplyRenderer
{
    private readonly Environment $twig;

    /** @var list<string> locales with a catalog, in glob (alphabetical) order */
    private readonly array $languages;

    /** @var list<string> configured default render languages (template.language) */
    private readonly array $defaultLanguages;

    private readonly MjmlConverter $mjmlConverter;

    private readonly DepartmentLabels $departments;

    /**
     * @param null|string                 $translationsPath directory with autoresponder.{locale}.yaml
     *                                                      catalogs; null or missing = no languages
     * @param null|string                 $logoUrl          per-install logo (template.urls.logo); a
     *                                                      data-file logo_url may override it
     * @param null|MjmlConverter          $mjmlConverter    converter for templates that render MJML
     *                                                      markup (detected by the <mjml> output prefix)
     * @param array<string, string>       $urls             template.urls map (logo + social profiles)
     * @param null|string                 $organization     footer organization (template.organization)
     * @param list<array<string, string>> $departments      template.departments locale maps
     * @param null|list<string>|string    $defaultLanguages template.language default(s)
     */
    public function __construct(
        private readonly string $templatePath,
        ?string $translationsPath = null,
        private readonly ?string $logoUrl = null,
        ?MjmlConverter $mjmlConverter = null,
        private readonly array $urls = [],
        private readonly ?string $organization = null,
        array $departments = [],
        array|string|null $defaultLanguages = null,
    ) {
        $this->departments = new DepartmentLabels($departments);
        $this->defaultLanguages = LanguageSelection::normalize($defaultLanguages);
        $this->twig = new Environment(
            new FilesystemLoader(dirname($templatePath)),
            ['autoescape' => false],
        );

        // The extension is always registered: {% trans %} blocks and the
        // |trans filter must resolve even without any catalog.
        $this->twig->addExtension(new TranslationExtension($this->buildTranslator($translationsPath)));

        $this->languages = $this->discoverLanguages($translationsPath);
        $this->mjmlConverter = $mjmlConverter ?? new MjmlConverter();
    }

    /** @return list<string> the locales with a translation catalog */
    public function languages(): array
    {
        return $this->languages;
    }

    /** @return list<string> the configured template.language default(s) */
    public function defaultLanguages(): array
    {
        return $this->defaultLanguages;
    }

    /**
     * Resolve the effective ordered language selection for one render.
     *
     * @param null|list<string>|string $language
     *
     * @return list<string>
     */
    public function resolveLanguagesFor(array|string|null $language = null): array
    {
        return $this->resolveLanguages($language);
    }

    /** @param array<string, mixed> $context */
    public function render(array $context): string
    {
        return trim($this->twig->render(basename($this->templatePath), $context));
    }

    /**
     * Render an auto-reply message, enriched with template data from a
     * JSON/YAML data file. The scheduling dates, the inclusive flag and the
     * render languages are injected automatically (CLI/configuration is
     * authoritative over the data file); per-language data values use locale
     * maps resolved as key[lang] ?? key. The logo URL is config-backed but a
     * data-file value may override it.
     *
     * @param null|list<string>|string $language  one or more render languages;
     *                                            null/empty = template.language,
     *                                            then the first catalog
     * @param array<string, mixed>     $extraData inline template data merged over
     *                                            the data file (used by the inbox);
     *                                            schedule values stay authoritative
     */
    public function renderMessage(
        ?string $dataFile,
        ?string $startDate,
        ?string $endDate,
        ?bool $inclusive = null,
        array|string|null $language = null,
        array $extraData = [],
    ): string {
        return $this->convert($this->renderMessageSource(
            $dataFile,
            $startDate,
            $endDate,
            $inclusive,
            $language,
            $extraData,
        ));
    }

    /**
     * Render the raw template source without converting MJML markup. This is
     * what the template studio uses to show the MJML that would be pasted into
     * the try-it-live editor; the production path uses renderMessage().
     *
     * @param null|list<string>|string $language
     * @param array<string, mixed>     $extraData
     */
    public function renderMessageSource(
        ?string $dataFile,
        ?string $startDate,
        ?string $endDate,
        ?bool $inclusive = null,
        array|string|null $language = null,
        array $extraData = [],
    ): string {
        $renderLanguages = $this->resolveLanguages($language);

        $context = [
            'date' => new \DateTimeImmutable(),
            'languages' => $this->languages,
            'language' => $renderLanguages[0] ?? null,
            'render_languages' => $renderLanguages,
        ];
        if (null !== $startDate) {
            $context['startDate'] = $startDate;
        }
        if (null !== $endDate) {
            $context['endDate'] = $endDate;
        }
        if (null !== $inclusive) {
            $context['inclusive'] = $inclusive;
        }

        if (null !== $dataFile || [] !== $extraData) {
            $data = null !== $dataFile ? self::loadDataFile($dataFile) : [];
            // Inline data (e.g. one inbox entry) wins over the baseline data
            // file; the schedule values merged after it stay authoritative.
            $context = array_merge($data, $extraData, $context);
        }

        // The logo is per installation (template.urls.logo); the data file may
        // override it per campaign (e.g. a seasonal logo).
        if (null !== $this->logoUrl && !isset($context['logo_url'])) {
            $context['logo_url'] = $this->logoUrl;
        }

        if ([] !== $this->urls && !isset($context['urls'])) {
            $context['urls'] = $this->urls;
        }
        if (null !== $this->organization && !isset($context['organization'])) {
            $context['organization'] = $this->organization;
        }
        $context['social_share_networks'] = TemplateUrls::SHARE_NETWORKS;

        // Directory exports only carry the German department label; replace it
        // with the configured locale map before the template resolves
        // department[lang] ?? department.de ?? department.
        $context = $this->withDepartmentLabels($context);

        $message = $this->render($context);

        // The shipped templates render their sections from the catalogs; an
        // empty render without any catalog would silently store an empty
        // auto-reply, so surface it loudly instead.
        if ('' === $message && [] === $this->languages) {
            throw new \RuntimeException(
                'No autoresponder translation catalogs found - the template sentences come from '
                .'resources/translations/autoresponder.{locale}.yaml (see template.paths.translations).',
            );
        }

        return $message;
    }

    /**
     * Convert rendered MJML markup to final HTML. Text templates pass through
     * unchanged.
     */
    public function convert(string $message): string
    {
        if (!str_starts_with(ltrim($message), '<mjml')) {
            return $message;
        }

        try {
            return $this->mjmlConverter->convert($message);
        } catch (\Throwable $e) {
            throw new \RuntimeException(sprintf('Unable to convert the MJML template to HTML: %s', $e->getMessage()), 0, $e);
        }
    }

    /**
     * Load template data from a JSON or YAML file (extension-based with a
     * content fallback) into a flat variable map.
     *
     * @return array<string, mixed>
     */
    public static function loadDataFile(string $dataFile): array
    {
        if (!is_file($dataFile) || !is_readable($dataFile)) {
            throw new \RuntimeException(sprintf('Cannot read autoresponder data file: %s', $dataFile));
        }

        $contents = (string) file_get_contents($dataFile);
        $extension = strtolower(pathinfo($dataFile, PATHINFO_EXTENSION));

        if ('json' === $extension) {
            return self::parseJson($contents, $dataFile);
        }
        if ('yaml' === $extension || 'yml' === $extension) {
            return self::parseYaml($contents, $dataFile);
        }

        try {
            return self::parseJson($contents, $dataFile);
        } catch (\Throwable) {
            return self::parseYaml($contents, $dataFile);
        }
    }

    /**
     * Normalize a requested language selection and validate it against the
     * catalogs. An explicit selection wins over template.language; the first
     * catalog is the last fallback.
     *
     * @param null|list<string>|string $language
     *
     * @return list<string>
     */
    private function resolveLanguages(array|string|null $language): array
    {
        $requested = LanguageSelection::normalize($language);
        if ([] === $requested) {
            $requested = $this->defaultLanguages;
        }
        if ([] === $requested && [] !== $this->languages) {
            $requested = [$this->languages[0]];
        }

        $unknown = array_values(array_diff($requested, $this->languages));
        if ([] !== $unknown) {
            throw new UnknownLanguageException(sprintf(
                'Unknown autoresponder language "%s". Available: %s',
                implode(', ', $unknown),
                implode(', ', $this->languages),
            ));
        }

        return $requested;
    }

    /**
     * Resolve `data.department` against template.departments.
     *
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    private function withDepartmentLabels(array $context): array
    {
        if (!array_key_exists('department', $context)) {
            return $context;
        }

        $department = $context['department'];

        if (is_string($department)) {
            $department = trim($department);
            $match = $this->departments->find($department);
            $context['department'] = $match ?? $department;

            return $context;
        }

        if (!is_array($department)) {
            return $context;
        }

        if ([] === $department) {
            $context['department'] = '';

            return $context;
        }

        $german = $department['de'] ?? null;
        if (is_string($german)) {
            $match = $this->departments->find($german);
            if (null !== $match) {
                // The explicit map wins for values it carries; the list fills
                // in locales it does not.
                $context['department'] = array_merge($match, $department);

                return $context;
            }
        }

        // A map without a German key would otherwise render as an array; use
        // its first label for every language instead.
        if (!isset($department['de'])) {
            $first = reset($department);
            $context['department'] = is_scalar($first) ? (string) $first : '';
        }

        return $context;
    }

    /**
     * Build the catalog-backed translator for the 'autoresponder' domain.
     * Every autoresponder.{locale}.yaml in the translations path is loaded for
     * its locale; 'de' is the fallback locale, so a missing entry degrades to
     * the German text - never a raw key, never a failed render.
     */
    private function buildTranslator(?string $translationsPath): Translator
    {
        $translator = new Translator('de');
        $translator->addLoader('yaml', new YamlFileLoader());

        if (null !== $translationsPath && is_dir($translationsPath)) {
            foreach ($this->discoverLanguages($translationsPath) as $locale) {
                $translator->addResource('yaml', $translationsPath.'/autoresponder.'.$locale.'.yaml', $locale, 'autoresponder');
            }
        }
        $translator->setFallbackLocales(['de']);

        return $translator;
    }

    /** @return list<string> locales with a catalog file, in glob order */
    private function discoverLanguages(?string $translationsPath): array
    {
        if (null === $translationsPath || !is_dir($translationsPath)) {
            return [];
        }

        // scandir (not glob): glob() returns nothing for phar:// paths.
        $languages = [];
        foreach (scandir($translationsPath) ?: [] as $entry) {
            if (preg_match('/^autoresponder\.([^.]+)\.yaml$/', $entry, $matches)) {
                $languages[] = $matches[1];
            }
        }
        sort($languages);

        return $languages;
    }

    /** @return array<string, mixed> */
    private static function parseJson(string $contents, string $dataFile): array
    {
        try {
            $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException(sprintf('Data file "%s" is not valid JSON: %s', $dataFile, $e->getMessage()), 0, $e);
        }

        if (!is_array($data)) {
            throw new \RuntimeException(sprintf('Data file "%s" must contain a JSON object.', $dataFile));
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private static function parseYaml(string $contents, string $dataFile): array
    {
        try {
            $data = Yaml::parse($contents);
        } catch (ParseException $e) {
            throw new \RuntimeException(sprintf('Data file "%s" is not valid YAML: %s', $dataFile, $e->getMessage()), 0, $e);
        }

        if (!is_array($data)) {
            throw new \RuntimeException(sprintf('Data file "%s" must contain a YAML mapping.', $dataFile));
        }

        return $data;
    }
}
