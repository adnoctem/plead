<?php

declare(strict_types=1);

namespace App\Gateway;

use PleskX\Api\Client;
use PleskX\Api\Exception;
use PleskX\Api\XmlResponse;

/** Packet transport for the XML operations used by PleskMailGateway. */
final class PleskXmlClient
{
    /** @var \Closure(string, string, list<string>, ?string): array{int, string} */
    private readonly \Closure $transport;

    /** @param list<string> $headers */
    public function __construct(private readonly PleskEndpoint $endpoint, private readonly array $headers, ?\Closure $transport = null)
    {
        $this->transport = $transport ?? PleskHttpTransport::request(...);
    }

    public function getPacket(): \SimpleXMLElement
    {
        return new \SimpleXMLElement('<packet/>');
    }

    public function request(\SimpleXMLElement $packet, int $mode = Client::RESPONSE_SHORT): XmlResponse
    {
        $response = $this->send($packet);
        $error = ($response->xpath('//status[text()="error"]/..') ?: [])[0] ?? null;
        if (null !== $error) {
            throw new Exception((string) $error->errtext, (int) $error->errcode);
        }

        if (Client::RESPONSE_FULL === $mode) {
            return $response;
        }

        $result = ($response->xpath('//result') ?: [])[0] ?? null;

        return new XmlResponse(null === $result ? '<result/>' : (string) $result->asXML());
    }

    /**
     * @param list<array<string, mixed>> $requests
     *
     * @return list<\SimpleXMLElement>
     */
    public function multiRequest(array $requests, int $mode): array
    {
        $packet = $this->getPacket();
        foreach ($requests as $request) {
            $this->append($packet, $request);
        }

        $responses = [];
        foreach ($this->send($packet)->children() as $operation) {
            $response = new \SimpleXMLElement('<packet>'.$operation->asXML().'</packet>');
            if (Client::RESPONSE_FULL === $mode) {
                $responses[] = $response;
            } elseif ($results = $response->xpath('//result')) {
                $responses[] = $results[0];
            }
        }

        return $responses;
    }

    /** @param array<string, mixed> $nodes */
    private function append(\SimpleXMLElement $parent, array $nodes): void
    {
        foreach ($nodes as $name => $value) {
            $child = $parent->addChild($name);
            if (is_array($value)) {
                $this->append($child, $value);
            } else {
                $child[0] = (string) $value;
            }
        }
    }

    private function send(\SimpleXMLElement $packet): XmlResponse
    {
        $url = sprintf('%s://%s:%d/enterprise/control/agent.php', $this->endpoint->protocol, $this->endpoint->host, $this->endpoint->port);
        [$status, $body] = ($this->transport)('POST', $url, $this->headers, (string) $packet->asXML());
        if (200 !== $status) {
            throw new \RuntimeException(sprintf('Plesk XML request failed (HTTP %d).', $status));
        }

        return new XmlResponse($body, LIBXML_NONET);
    }
}
