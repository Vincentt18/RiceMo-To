<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** AiClient settings and reading a model's reply; no network (the API tests use the fake AI service). */
final class AiClientTest extends TestCase
{
    public function testAiIsOffUntilAServiceAndModelAreSet(): void
    {
        self::assertNull(AiClient::fromSettings([]));
        self::assertNull(AiClient::fromSettings(['AI_BASE_URL' => 'https://api.groq.com/openai/v1', 'AI_MODEL' => ' ']));
        $client = AiClient::fromSettings(['AI_BASE_URL' => 'http://localhost:11434/v1/', 'AI_MODEL' => 'llama3.2:3b']);
        self::assertNotNull($client);
        self::assertSame('localhost · llama3.2:3b', $client->label());
    }

    public function testBadSettingsAreRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AiClient::fromSettings(['AI_BASE_URL' => 'ftp://example.com', 'AI_MODEL' => 'x']);
    }

    public function testUnknownJsonModeIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AiClient::fromSettings(['AI_BASE_URL' => 'https://example.com/v1', 'AI_MODEL' => 'x', 'AI_JSON_MODE' => 'yaml']);
    }

    public function testReadsTheJsonObjectInAReply(): void
    {
        self::assertSame(['a' => 1], AiClient::decodeObject('{"a":1}'));
        self::assertSame(['a' => 1], AiClient::decodeObject("Sure!\n```json\n{\"a\":1}\n```"));
        self::assertSame(['a' => [1, 2]], AiClient::decodeObject('Here it is: {"a":[1,2]} Enjoy.'));
    }

    public function testRepliesThatAreNotAJsonObjectFail(): void
    {
        foreach (['No idea, sorry.', '[1,2,3]', '{"a":', ''] as $reply) {
            try {
                AiClient::decodeObject($reply);
                self::fail('Accepted: ' . $reply);
            } catch (AiException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
