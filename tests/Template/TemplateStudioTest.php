<?php

declare(strict_types=1);

namespace App\Tests\Template;

use App\Template\MjmlConverter;
use App\Template\RenderedTemplate;
use App\Template\TemplateRenderRequest;
use App\Template\TemplateStudio;
use App\Tests\Support\FakeBin;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversNothing]
final class TemplateStudioTest extends TestCase
{
    private string $base;
    private string $textTemplate;
    private string $mjmlTemplate;
    private string $translations;
    private string $dataFile;
    private TemplateStudio $studio;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir().'/plead-template-studio-'.bin2hex(random_bytes(4));
        mkdir($this->base.'/templates', 0o777, true);
        mkdir($this->base.'/translations', 0o777, true);

        $this->textTemplate = $this->base.'/templates/message.txt.twig';
        file_put_contents(
            $this->textTemplate,
            "{% for lang in render_languages|default([language]) %}{{ 'greeting'|trans({}, 'autoresponder', lang) }}|{{ 'absence'|trans({}, 'autoresponder', lang) }}|{{ 'forwarded_to'|trans({}, 'autoresponder', lang) }}|{{ deputyEmail ?? '' }}|{{ organization }}|{{ urls.github ?? '' }}|{{ department[lang] ?? department.de ?? department }}{% if not loop.last %}---{% endif %}{% endfor %}",
        );

        $this->mjmlTemplate = $this->base.'/templates/message.mjml.twig';
        file_put_contents(
            $this->mjmlTemplate,
            '<mjml><mj-body><mj-section><mj-column><mj-text>{{ \'greeting\'|trans({}, "autoresponder", language) }}</mj-text></mj-column></mj-section></mj-body></mjml>',
        );

        $this->translations = $this->base.'/translations';
        file_put_contents($this->translations.'/autoresponder.de.yaml', implode("\n", [
            'greeting: "Hallo"',
            'absence: "abwesend"',
            'forwarded_to: "an %deputy% weitergeleitet"',
        ]));
        file_put_contents($this->translations.'/autoresponder.en.yaml', implode("\n", [
            'greeting: "Hello"',
            'absence: "away"',
            'forwarded_to: "forwarded to %deputy%"',
        ]));

        $this->dataFile = $this->base.'/data.yaml';
        file_put_contents($this->dataFile, 'firstname: Erika');

        $fakeMjml = FakeBin::install(dirname(__DIR__).'/Support/fake-bin/mjml.php', $this->base.'/fake-mjml');

        $this->studio = new TemplateStudio([
            'template' => [
                'paths' => [
                    'auto_reply' => $this->textTemplate,
                    'translations' => $this->translations,
                ],
                'organization' => 'ACME',
                'urls' => [
                    'logo' => 'https://example.com/logo.png',
                    'github' => 'https://github.com/acme',
                    'x' => 'https://x.com/acme',
                ],
                'departments' => [
                    ['de' => 'Verkauf', 'en' => 'Sales'],
                ],
                'language' => 'de',
            ],
            'watch' => [
                'inbox' => [
                    'template' => $this->mjmlTemplate,
                    'translations' => $this->translations,
                    'data_file' => $this->dataFile,
                    'inclusive' => true,
                ],
            ],
        ], [], new MjmlConverter($fakeMjml));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->base);
    }

    public function testDefaultsFollowTheConfig(): void
    {
        self::assertSame($this->textTemplate, $this->studio->defaultTemplate());
        self::assertSame($this->mjmlTemplate, $this->studio->defaultTemplate(true));
        self::assertSame($this->translations, $this->studio->defaultTranslations());
        self::assertSame($this->dataFile, $this->studio->defaultDataFile(true));
        self::assertTrue($this->studio->defaultInclusive(true));
        self::assertSame('de', $this->studio->defaultLanguage());
        self::assertSame(['de'], $this->studio->defaultLanguages());
        self::assertSame('https://example.com/logo.png', $this->studio->defaultLogoUrl());
    }

    public function testDefaultLanguageListIsPreserved(): void
    {
        $studio = new TemplateStudio([
            'template' => ['language' => ['de', 'en']],
            'watch' => ['inbox' => ['language' => ['en', 'de']]],
        ]);

        self::assertSame(['de', 'en'], $studio->defaultLanguages());
        self::assertSame(['en', 'de'], $studio->defaultLanguages(true));
    }

    public function testBilingualRenderUsesBothLanguages(): void
    {
        $result = $this->studio->render($this->request($this->textTemplate, null, ['de', 'en']));

        self::assertStringContainsString('Hallo', $result->source);
        self::assertStringContainsString('Hello', $result->source);
        self::assertSame(['de', 'en'], $result->renderLanguages);
    }

    public function testDepartmentScalarIsMappedForEnglish(): void
    {
        $result = $this->studio->render(new TemplateRenderRequest(
            $this->textTemplate,
            null,
            $this->translations,
            null,
            'en',
            null,
            '2026-11-10T00:00:00+01:00',
            '2026-11-17T23:59:59+01:00',
            true,
            ['department' => 'Verkauf'],
        ));

        self::assertStringContainsString('|Sales', $result->source);
    }

    public function testRendersTextSourceAndHtml(): void
    {
        $result = $this->studio->render($this->request($this->textTemplate));

        self::assertSame(RenderedTemplate::KIND_TEXT, $result->kind);
        self::assertStringContainsString('Hallo', $result->source);
        self::assertStringContainsString('abwesend', $result->source);
        self::assertStringContainsString('ACME', $result->source);
        self::assertStringContainsString('https://github.com/acme', $result->source);
        self::assertSame($result->source, $result->html);
    }

    public function testRendersMjmlSourceAndConvertedHtml(): void
    {
        $result = $this->studio->render($this->request($this->mjmlTemplate));

        self::assertSame(RenderedTemplate::KIND_MJML, $result->kind);
        self::assertStringStartsWith('<mjml', ltrim($result->source));
        self::assertStringContainsString('<!doctype html>', $result->html);
        self::assertStringContainsString('Hallo', $result->html);
    }

    public function testShippedTemplateRendersConfiguredSocialLinksAndOrganization(): void
    {
        $request = new TemplateRenderRequest(
            dirname(__DIR__, 2).'/resources/templates/autoresponder.mjml.twig',
            null,
            dirname(__DIR__, 2).'/resources/translations',
            null,
            'de',
            null,
            '2026-11-10T00:00:00+01:00',
            '2026-11-17T23:59:59+01:00',
            true,
        );

        $result = $this->studio->render($request);

        self::assertStringContainsString('<mj-social-element name="github" href="https://github.com/acme"', $result->source);
        self::assertStringContainsString('<mj-social-element name="x-noshare" href="https://x.com/acme"', $result->source);
        self::assertStringContainsString('https://example.com/logo.png', $result->source);
        self::assertStringContainsString('ACME', $result->source);
        self::assertStringNotContainsString('instagram', $result->source);
    }

    public function testDeputyEmailReachesTheTemplate(): void
    {
        $request = $this->request($this->textTemplate, 'deputy@example.com');
        $result = $this->studio->render($request);

        self::assertStringContainsString('deputy@example.com', $result->source);
    }

    public function testStateHashChangesWhenTheTemplateChanges(): void
    {
        $request = $this->request($this->textTemplate);
        $before = $this->studio->stateHash($request);

        file_put_contents($this->textTemplate, 'changed');
        clearstatcache(true, $this->textTemplate);

        self::assertNotSame($before, $this->studio->stateHash($request));
    }

    public function testTemplatesAndDataFilesAreDiscovered(): void
    {
        self::assertContains(realpath($this->textTemplate) ?: $this->textTemplate, $this->studio->templates());
        self::assertContains(realpath($this->mjmlTemplate) ?: $this->mjmlTemplate, $this->studio->templates());
        self::assertContains(realpath($this->dataFile) ?: $this->dataFile, $this->studio->dataFiles());
    }

    public function testMissingTemplateFailsClearly(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Template not found');

        $this->studio->render($this->request($this->base.'/missing.twig'));
    }

    /** @param null|list<string>|string $language */
    private function request(
        string $template,
        ?string $deputy = null,
        array|string|null $language = 'de',
    ): TemplateRenderRequest {
        return new TemplateRenderRequest(
            $template,
            $this->dataFile,
            $this->translations,
            null,
            $language,
            $deputy,
            '2026-11-10T00:00:00+01:00',
            '2026-11-17T23:59:59+01:00',
            true,
        );
    }

    private function removeDirectory(string $directory): void
    {
        foreach (scandir($directory) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }
            $path = $directory.'/'.$entry;
            is_dir($path) ? $this->removeDirectory($path) : @unlink($path);
        }
        @rmdir($directory);
    }
}
