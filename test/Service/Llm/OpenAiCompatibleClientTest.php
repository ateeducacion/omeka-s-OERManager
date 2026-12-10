<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Llm;

use OERManager\Service\Llm\HttpResult;
use OERManager\Service\Llm\LlmException;
use OERManager\Service\Llm\OpenAiCompatibleClient;
use PHPUnit\Framework\TestCase;

/**
 * TDD del adaptador OpenAI-compatible (chat/completions; cubre modelo local y
 * cualquier endpoint OpenAI-compatible, ADR-0008).
 */
final class OpenAiCompatibleClientTest extends TestCase
{
    private function okResult(string $text = 'hola', int $in = 7, int $out = 3): HttpResult
    {
        $body = json_encode([
            'choices' => [['message' => ['role' => 'assistant', 'content' => $text]]],
            'usage' => ['prompt_tokens' => $in, 'completion_tokens' => $out],
        ]);
        return new HttpResult(200, (string) $body);
    }

    public function testBuildsChatCompletionsRequest(): void
    {
        $transport = new FakeTransport($this->okResult());
        $client = new OpenAiCompatibleClient($transport, [
            'api_key' => 'sk-local',
            'model' => 'local-model',
            'base_url' => 'http://localhost:8080/v1',
        ]);

        $client->chat(
            [['role' => 'user', 'content' => 'clasifica']],
            ['system' => 'sistema', 'max_tokens' => 256, 'json' => true]
        );

        $this->assertSame('POST', $transport->method);
        $this->assertSame('http://localhost:8080/v1/chat/completions', $transport->url);
        $this->assertSame('Bearer sk-local', $transport->headers['Authorization'] ?? null);

        $body = $transport->decodedBody();
        $this->assertSame('local-model', $body['model']);
        $this->assertSame(256, $body['max_tokens']);
        $this->assertSame(
            [['role' => 'system', 'content' => 'sistema'], ['role' => 'user', 'content' => 'clasifica']],
            $body['messages']
        );
        $this->assertSame(['type' => 'json_object'], $body['response_format']);
    }

    public function testNoJsonModeWhenNotRequested(): void
    {
        $transport = new FakeTransport($this->okResult());
        $client = new OpenAiCompatibleClient($transport, ['api_key' => 'k', 'model' => 'm', 'base_url' => 'http://x/v1']);
        $client->chat([['role' => 'user', 'content' => 'x']]);
        $this->assertArrayNotHasKey('response_format', $transport->decodedBody());
    }

    public function testParsesChoiceAndUsage(): void
    {
        $transport = new FakeTransport($this->okResult('respuesta', 9, 4));
        $client = new OpenAiCompatibleClient($transport, ['api_key' => 'k', 'model' => 'm', 'base_url' => 'http://x/v1']);
        $result = $client->chat([['role' => 'user', 'content' => 'x']]);
        $this->assertSame('respuesta', $result->text());
        $this->assertSame(9, $result->inputTokens());
        $this->assertSame(4, $result->outputTokens());
    }

    /**
     * TASK-059 instrumentation: OpenRouter returns the real charged `usage.cost`
     * and the model that served the call in every response. Both are kept to
     * compare strategies on real cost, not on a price table.
     */
    public function testKeepsTheChargedCostAndTheServingModelWhenTheProviderSendsThem(): void
    {
        $body = (string) json_encode([
            'choices' => [['message' => ['role' => 'assistant', 'content' => 'ok']]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 4, 'cost' => 0.00014],
            'model' => 'openai/gpt-4o-mini-2024-07-18',
        ]);
        $client = new OpenAiCompatibleClient(new FakeTransport(new HttpResult(200, $body)),
            ['api_key' => 'k', 'model' => 'openai/gpt-4o-mini', 'base_url' => 'https://openrouter.ai/api/v1']);
        $result = $client->chat([['role' => 'user', 'content' => 'x']]);

        $this->assertSame(0.00014, $result->cost());
        $this->assertSame('openai/gpt-4o-mini-2024-07-18', $result->model());
    }

    /** A provider that sends no cost leaves it unknown, never zero; the model falls back to the configured one. */
    public function testCostIsUnknownWhenTheProviderDoesNotSendIt(): void
    {
        $client = new OpenAiCompatibleClient(new FakeTransport($this->okResult()),
            ['api_key' => 'k', 'model' => 'local-model', 'base_url' => 'http://localhost:8080/v1']);
        $result = $client->chat([['role' => 'user', 'content' => 'x']]);

        $this->assertNull($result->cost());
        $this->assertSame('local-model', $result->model());
    }

    public function testTranslatesImagePartToImageUrlAndSkipsDocument(): void
    {
        // Imágenes → image_url (data URL); el PDF no es representable aquí y se omite
        // (el gating de visión/PDF lo decide el extractor por capacidad, ADR-0011).
        $transport = new FakeTransport($this->okResult());
        $client = new OpenAiCompatibleClient($transport, ['api_key' => 'k', 'model' => 'm', 'base_url' => 'http://x/v1']);
        $client->chat([[
            'role' => 'user',
            'content' => [
                ['type' => 'text', 'text' => 'describe'],
                ['type' => 'image', 'media_type' => 'image/png', 'data' => 'BASE64IMG'],
                ['type' => 'document', 'media_type' => 'application/pdf', 'data' => 'BASE64PDF'],
            ],
        ]]);

        $this->assertSame([
            ['type' => 'text', 'text' => 'describe'],
            ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,BASE64IMG']],
        ], $transport->decodedBody()['messages'][0]['content']);
    }

    public function testReportsImageButNotPdfCapability(): void
    {
        $client = new OpenAiCompatibleClient(
            new FakeTransport($this->okResult()),
            ['api_key' => 'k', 'model' => 'm', 'base_url' => 'http://x/v1']
        );
        $this->assertTrue($client->supportsImages());
        $this->assertFalse($client->supportsPdf());
    }

    public function testReportsPdfCapabilityOnOpenRouter(): void
    {
        // OpenRouter acepta PDF de entrada (content part `file`, procesado nativo
        // en modelos Anthropic) → el rescate de PDF escaneado (ADR-0011) se
        // habilita también por este camino. Cierra la divergencia de ADR-0012.
        $client = new OpenAiCompatibleClient(
            new FakeTransport($this->okResult()),
            ['api_key' => 'k', 'model' => 'anthropic/claude-haiku-4.5', 'base_url' => 'https://openrouter.ai/api/v1']
        );
        $this->assertTrue($client->supportsPdf());
    }

    public function testTranslatesDocumentToFilePartOnOpenRouter(): void
    {
        $transport = new FakeTransport($this->okResult());
        $client = new OpenAiCompatibleClient($transport, [
            'api_key' => 'k',
            'model' => 'anthropic/claude-haiku-4.5',
            'base_url' => 'https://openrouter.ai/api/v1',
        ]);

        $client->chat([[
            'role' => 'user',
            'content' => [
                ['type' => 'text', 'text' => 'describe'],
                ['type' => 'document', 'media_type' => 'application/pdf', 'data' => 'BASE64PDF'],
            ],
        ]]);

        $this->assertSame([
            ['type' => 'text', 'text' => 'describe'],
            ['type' => 'file', 'file' => [
                'filename' => 'document.pdf',
                'file_data' => 'data:application/pdf;base64,BASE64PDF',
            ]],
        ], $transport->decodedBody()['messages'][0]['content']);
    }

    public function testDisablesReasoningOnOpenRouter(): void
    {
        // Paridad con Anthropic directo (razonamiento off por defecto): OpenRouter
        // puede traer reasoning activado según el modelo (default_enabled), así que
        // se apaga explícitamente con su parámetro documentado {"effort":"none"}.
        $transport = new FakeTransport($this->okResult());
        $client = new OpenAiCompatibleClient($transport, [
            'api_key' => 'k',
            'model' => 'anthropic/claude-opus-4.8',
            'base_url' => 'https://openrouter.ai/api/v1',
        ]);

        $client->chat([['role' => 'user', 'content' => 'x']]);

        $this->assertSame(['effort' => 'none'], $transport->decodedBody()['reasoning']);
    }

    /** TASK-068: a model that refuses reasoning off can be called with a configured effort instead. */
    public function testAConfiguredReasoningEffortReplacesTheDefaultOff(): void
    {
        $transport = new FakeTransport($this->okResult());
        $client = new OpenAiCompatibleClient($transport, [
            'api_key' => 'k',
            'model' => 'anthropic/claude-sonnet-5.5',
            'base_url' => 'https://openrouter.ai/api/v1',
            'reasoning_effort' => 'low',
        ]);

        $client->chat([['role' => 'user', 'content' => 'x']]);

        $this->assertSame(['effort' => 'low'], $transport->decodedBody()['reasoning']);
    }

    /**
     * TASK-068: a model that refuses reasoning off answers 400 «Reasoning is
     * mandatory». The client retries once with low effort, remembers it for its
     * next calls, and raises max_tokens so the reasoning does not truncate the answer.
     */
    public function testAModelThatRequiresReasoningIsRetriedWithLowEffortAndRemembered(): void
    {
        $refusal = new HttpResult(400, '{"error":{"message":"Reasoning is mandatory for this endpoint and cannot be disabled.","code":400}}');
        $transport = new class ([$refusal, $this->okResult('uno'), $this->okResult('dos')]) implements \OERManager\Service\Llm\HttpTransportInterface {
            /** @var list<array<string,mixed>> */
            public array $bodies = [];

            /** @param list<HttpResult> $results */
            public function __construct(private array $results)
            {
            }

            public function send(string $method, string $url, array $headers, string $body): HttpResult
            {
                $this->bodies[] = json_decode($body, true);
                return array_shift($this->results);
            }
        };
        $client = new OpenAiCompatibleClient($transport, [
            'api_key' => 'k', 'model' => 'google/gemini-3.7-flash', 'base_url' => 'https://openrouter.ai/api/v1',
        ]);

        $this->assertSame('uno', $client->chat([['role' => 'user', 'content' => 'x']], ['max_tokens' => 1024])->text());
        $this->assertSame('dos', $client->chat([['role' => 'user', 'content' => 'y']], ['max_tokens' => 1024])->text());

        $this->assertSame(['effort' => 'none'], $transport->bodies[0]['reasoning']);
        $this->assertSame(1024, $transport->bodies[0]['max_tokens']);
        $this->assertSame(['effort' => 'low'], $transport->bodies[1]['reasoning']);
        $this->assertSame(4096, $transport->bodies[1]['max_tokens']);
        $this->assertSame(['effort' => 'low'], $transport->bodies[2]['reasoning'], 'remembered: no second refusal');
        $this->assertCount(3, $transport->bodies);
    }

    public function testAnotherBadRequestIsNotRetried(): void
    {
        $transport = new FakeTransport(new HttpResult(400, '{"error":{"message":"Invalid model","code":400}}'));
        $client = new OpenAiCompatibleClient($transport, [
            'api_key' => 'k', 'model' => 'nope/nope', 'base_url' => 'https://openrouter.ai/api/v1',
        ]);
        $this->expectException(\OERManager\Service\Llm\LlmException::class);
        $client->chat([['role' => 'user', 'content' => 'x']]);
    }

    public function testAConfiguredEffortRaisesMaxTokensToLeaveRoomForReasoning(): void
    {
        $transport = new FakeTransport($this->okResult());
        $client = new OpenAiCompatibleClient($transport, [
            'api_key' => 'k', 'model' => 'openai/gpt-5.6-luna', 'base_url' => 'https://openrouter.ai/api/v1',
            'reasoning_effort' => 'medium',
        ]);
        $client->chat([['role' => 'user', 'content' => 'x']], ['max_tokens' => 512]);
        $this->assertSame(['effort' => 'medium'], $transport->decodedBody()['reasoning']);
        $this->assertSame(4096, $transport->decodedBody()['max_tokens']);
    }

    public function testNoReasoningParamOnGenericEndpoints(): void
    {
        // Los endpoints genéricos (vLLM, Ollama…) pueden rechazar parámetros no
        // estándar: el apagado de reasoning solo se envía a OpenRouter.
        $transport = new FakeTransport($this->okResult());
        $client = new OpenAiCompatibleClient($transport, [
            'api_key' => 'k',
            'model' => 'm',
            'base_url' => 'http://localhost:8080/v1',
        ]);

        $client->chat([['role' => 'user', 'content' => 'x']]);

        $this->assertArrayNotHasKey('reasoning', $transport->decodedBody());
    }

    public function testThrowsOnErrorStatus(): void
    {
        $transport = new FakeTransport(new HttpResult(500, '{"error":"boom"}'));
        $client = new OpenAiCompatibleClient($transport, ['api_key' => 'k', 'model' => 'm']);
        $this->expectException(LlmException::class);
        $client->chat([['role' => 'user', 'content' => 'x']]);
    }

    public function testThrowsOnErrorBodyWithSuccessStatus(): void
    {
        // TASK-026: OpenRouter puede devolver 200 con el error EN EL CUERPO. Leer
        // solo `choices[0].message.content` lo convertía en una cadena vacía que
        // el pipeline aceptaba en silencio: 10 min de espera y cero diagnóstico.
        $transport = new FakeTransport(
            new HttpResult(200, '{"error":{"message":"El fichero excede el tamaño admitido","code":413}}')
        );
        $client = new OpenAiCompatibleClient(
            $transport,
            ['api_key' => 'k', 'model' => 'm', 'base_url' => 'https://openrouter.ai/api/v1']
        );

        $this->expectException(LlmException::class);
        $this->expectExceptionMessageMatches('/excede el tamaño admitido/');
        $client->chat([['role' => 'user', 'content' => 'x']]);
    }

    public function testEmptyChoicesIsNotMistakenForAnError(): void
    {
        // Una respuesta legítima sin texto (el modelo no dijo nada) NO es un error
        // del proveedor: se devuelve vacía y quien llama decide.
        $transport = new FakeTransport(new HttpResult(200, '{"choices":[{"message":{"content":""}}]}'));
        $client = new OpenAiCompatibleClient(
            $transport,
            ['api_key' => 'k', 'model' => 'm', 'base_url' => 'https://openrouter.ai/api/v1']
        );

        $this->assertSame('', $client->chat([['role' => 'user', 'content' => 'x']])->text());
    }
}
