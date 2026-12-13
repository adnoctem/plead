<?php

declare(strict_types=1);

namespace App\Tests\Template\DevServer;

use App\Template\DevServer\Server;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversNothing]
final class ServerTest extends TestCase
{
    private string $base;
    private string $template;
    private string $dataFile;
    private string $configFile;
    private Server $server;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir().'/plead-dev-server-'.bin2hex(random_bytes(4));
        mkdir($this->base.'/templates', 0o777, true);
        mkdir($this->base.'/translations', 0o777, true);

        $this->template = $this->base.'/templates/message.txt.twig';
        file_put_contents(
            $this->template,
            "{% for lang in render_languages|default([language]) %}{% if deputyEmail is defined and deputyEmail %}forwarding:{{ deputyEmail }}{% else %}{{ 'absence'|trans({}, 'autoresponder', lang) }}{% endif %}{% if not loop.last %}---{% endif %}{% endfor %}",
        );

        file_put_contents($this->base.'/translations/autoresponder.de.yaml', 'absence: "nicht weitergeleitet"');
        file_put_contents($this->base.'/translations/autoresponder.en.yaml', 'absence: "not forwarded"');

        $this->dataFile = $this->base.'/data.yaml';
        file_put_contents($this->dataFile, 'firstname: Erika');

        $this->configFile = $this->base.'/plead.yaml';
        file_put_contents($this->configFile, implode("\n", [
            'servers:',
            '    - host: fake.local',
            '      secret_key: test-key',
            'template:',
            '    paths:',
            '        auto_reply: '.$this->template,
            '        translations: '.$this->base.'/translations',
            '    language: de',
            'watch:',
            '    inbox:',
            '        template: '.$this->template,
            '        translations: '.$this->base.'/translations',
            '        data_file: '.$this->dataFile,
            '',
        ]));

        $this->server = new Server([
            'config_file' => $this->configFile,
            'inbox' => true,
            'template' => $this->template,
            'data_file' => $this->dataFile,
            'translations' => $this->base.'/translations',
            'logo_url' => null,
            'language' => 'de',
            'deputy_email' => null,
            'start_date' => '2026-11-10T00:00:00+01:00',
            'end_date' => '2026-11-17T23:59:59+01:00',
            'inclusive' => true,
            'watch' => true,
        ]);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->base);
    }

    public function testRenderReturnsSourceAndHtml(): void
    {
        $body = $this->request('/api/render', ['language' => 'de']);
        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

        self::assertTrue($data['ok']);
        self::assertSame('text', $data['kind']);
        self::assertStringContainsString('nicht weitergeleitet', $data['source']);
        self::assertSame($data['source'], $data['html']);
    }

    public function testExplicitEmptyDeputyClearsTheStateDefault(): void
    {
        $server = new Server([
            'config_file' => $this->configFile,
            'inbox' => true,
            'template' => $this->template,
            'data_file' => $this->dataFile,
            'translations' => $this->base.'/translations',
            'logo_url' => null,
            'language' => 'de',
            'deputy_email' => 'deputy@example.com',
            'start_date' => '2026-11-10T00:00:00+01:00',
            'end_date' => '2026-11-17T23:59:59+01:00',
            'inclusive' => true,
            'watch' => true,
        ]);

        ob_start();
        $server->handle(['REQUEST_URI' => '/api/render'], ['language' => 'de']);
        $default = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('forwarding:deputy@example.com', $default['source']);

        ob_start();
        $server->handle(['REQUEST_URI' => '/api/render'], ['language' => 'de', 'deputy' => '']);
        $data = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);

        self::assertTrue($data['ok']);
        self::assertStringContainsString('nicht weitergeleitet', $data['source']);
        self::assertStringNotContainsString('forwarding:', $data['source']);
    }

    public function testStateListsTemplatesDataFilesAndLanguages(): void
    {
        $body = $this->request('/api/state', ['language' => 'de']);
        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

        self::assertTrue($data['ok']);
        self::assertContains('de', $data['languages']);
        self::assertSame(['de'], $data['current']['languages']);
        self::assertNotEmpty($data['templates']);
        self::assertNotEmpty($data['dataFiles']);
        self::assertTrue($data['watch']);
    }

    public function testMultipleLanguagesRenderAndAreExposed(): void
    {
        $body = $this->request('/api/render', ['language' => 'de,en']);
        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

        self::assertTrue($data['ok']);
        self::assertSame(['de', 'en'], $data['render_languages']);
        self::assertStringContainsString('nicht weitergeleitet', $data['source']);
        self::assertStringContainsString('not forwarded', $data['source']);
        self::assertStringContainsString('---', $data['source']);
    }

    public function testSocialLinkOverridesPreserveOrderAndAllowRepeatedNetworks(): void
    {
        file_put_contents($this->dataFile, "urls:\n  logo: https://example.com/logo.png\n  web: https://example.com/default\n");
        file_put_contents($this->template, "{{ urls.logo }}|{% for link in social_links %}{{ link.name }}={{ link.url }};{% else %}{{ urls.web|default('') }}{% endfor %}");
        $state = json_decode($this->request('/api/state'), true, 512, JSON_THROW_ON_ERROR);
        self::assertContains('web', $state['socialNetworks']);
        self::assertNotContains('logo', $state['socialNetworks']);
        self::assertSame(['web' => 'https://example.com/default'], $state['socialUrls']);

        $links = '[{"name":"web","url":"https://example.com/one"},{"name":"github","url":"https://github.com/example"},{"name":"web","url":"https://example.com/two"}]';
        $data = json_decode($this->request('/api/render', ['social' => $links]), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('https://example.com/logo.png|web=https://example.com/one;github=https://github.com/example;web=https://example.com/two;', $data['source']);
        $empty = json_decode($this->request('/api/render', ['social' => '[]']), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('https://example.com/logo.png|', $empty['source']);
        $default = json_decode($this->request('/api/render'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('https://example.com/logo.png|https://example.com/default', $default['source']);
    }

    public function testInvalidSocialLinksReturnAnEditorError(): void
    {
        foreach (['{}', '[{"name":"logo","url":"https://example.com"}]', '[{"name":"web","url":"file:///tmp/test"}]'] as $input) {
            $data = json_decode($this->request('/api/render', ['social' => $input]), true, 512, JSON_THROW_ON_ERROR);
            self::assertFalse($data['ok']);
            self::assertNotEmpty($data['error']);
        }
    }

    public function testUnknownTemplateIsRejected(): void
    {
        $body = $this->request('/api/render', ['template' => '/etc/passwd']);
        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

        self::assertFalse($data['ok']);
        self::assertStringContainsString('Unknown template', $data['error']);
    }

    public function testIndexAndUnknownPath(): void
    {
        $body = $this->request('/');
        self::assertStringContainsString('template studio', $body);

        $body = $this->request('/does-not-exist');
        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($data['ok']);
    }

    /** @param array<string, mixed> $get */
    private function request(string $path, array $get = []): string
    {
        ob_start();
        $this->server->handle(['REQUEST_URI' => $path], $get);
        $body = ob_get_clean();

        return false === $body ? '' : $body;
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
