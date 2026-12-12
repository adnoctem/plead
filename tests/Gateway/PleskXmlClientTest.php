<?php

declare(strict_types=1);

namespace App\Tests\Gateway;

use App\Gateway\PleskEndpoint;
use App\Gateway\PleskXmlClient;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use PleskX\Api\Client;
use PleskX\Api\Exception;

/** @internal */
#[CoversNothing]
final class PleskXmlClientTest extends TestCase
{
    public function testBatchSendsEveryFilterAndPreservesPerOperationErrors(): void
    {
        $client = new PleskXmlClient(
            PleskEndpoint::fromConfig('test.local'),
            ['KEY: dummy'],
            static function (string $method, string $url, array $headers, string $body): array {
                self::assertSame('POST', $method);
                self::assertSame('https://test.local:8443/enterprise/control/agent.php', $url);
                self::assertSame(['KEY: dummy'], $headers);
                $packet = new \SimpleXMLElement($body);
                self::assertSame(['1', '2'], array_map('strval', $packet->xpath('/packet/mail/get_info/filter/site-id')));

                return [200, '<packet><mail><get_info><result><status>ok</status></result></get_info></mail>'
                    .'<mail><get_info><result><status>error</status></result></get_info></mail></packet>'];
            }
        );
        $responses = $client->multiRequest([
            ['mail' => ['get_info' => ['filter' => ['site-id' => '1']]]],
            ['mail' => ['get_info' => ['filter' => ['site-id' => '2']]]],
        ], Client::RESPONSE_FULL);

        self::assertCount(2, $responses);
        self::assertSame('error', (string) $responses[1]->mail->get_info->result->status);
    }

    public function testSingleRequestPreservesPleskException(): void
    {
        $client = new PleskXmlClient(
            PleskEndpoint::fromConfig('test.local'),
            [],
            static fn (): array => [200, '<packet><system><status>error</status><errtext>missing</errtext><errcode>1013</errcode></system></packet>']
        );
        $this->expectException(Exception::class);
        $this->expectExceptionCode(1013);
        $client->request($client->getPacket());
    }
}
