<?php

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Tests\Fixtures\Agents\AssistantAgent;

beforeEach(function (): void {
    config(['ai.providers.openai' => [
        ...config('ai.providers.openai'),
        'key' => 'test-key',
    ]]);
});

test('http error response throws request exception', function (): void {
    Http::fake([
        'api.openai.com/*' => Http::response([
            'error' => [
                'type' => 'invalid_request_error',
                'message' => 'Invalid request: max_output_tokens must be at least 1',
            ],
        ], 400),
    ]);

    (new AssistantAgent)->prompt(
        'Hi',
        provider: 'openai',
    );
})->throws(RequestException::class);

test('rate limit response throws rate limited exception', function (): void {
    Http::fake([
        'api.openai.com/*' => Http::response([
            'error' => [
                'type' => 'rate_limit_error',
                'message' => 'Rate limit exceeded',
            ],
        ], 429),
    ]);

    (new AssistantAgent)->prompt(
        'Hi',
        provider: 'openai',
    );
})->throws(RateLimitedException::class);

test('insufficient quota response throws insufficient credits exception', function (): void {
    Http::fake([
        'api.openai.com/*' => Http::response([
            'error' => [
                'type' => 'insufficient_quota',
                'code' => 'insufficient_quota',
                'message' => 'You exceeded your current quota, please check your plan and billing details.',
            ],
        ], 429),
    ]);

    (new AssistantAgent)->prompt(
        'Hi',
        provider: 'openai',
    );
})->throws(InsufficientCreditsException::class);

test('overloaded response throws provider overloaded exception', function (): void {
    Http::fake([
        'api.openai.com/*' => Http::response([
            'error' => [
                'type' => 'server_error',
                'message' => 'The server is currently overloaded. Please try again later.',
            ],
        ], 503),
    ]);

    (new AssistantAgent)->prompt(
        'Hi',
        provider: 'openai',
    );
})->throws(ProviderOverloadedException::class);

test('server error response throws provider overloaded exception', function (): void {
    Http::fake([
        'api.openai.com/*' => Http::response([
            'error' => [
                'code' => 'server_error',
                'message' => 'An error occurred while processing your request. You can retry your request.',
            ],
        ], 500),
    ]);

    (new AssistantAgent)->prompt(
        'Hi',
        provider: 'openai',
    );
})->throws(ProviderOverloadedException::class);

test('server error response fails over to the next provider', function (): void {
    config(['ai.providers.backup' => ['driver' => 'groq', 'key' => 'test-key']]);

    Http::fake([
        'api.openai.com/*' => Http::response([
            'error' => ['code' => 'server_error', 'message' => 'You can retry your request.'],
        ], 500),
        'api.groq.com/*' => fakeGroqResponse('Hello from the backup.'),
    ]);

    $response = (new AssistantAgent)->prompt('Hi', provider: ['openai', 'backup']);

    expect($response->text)->toBe('Hello from the backup.')
        ->and($response->meta->provider)->toBe('backup');
});

test('error in 200 response throws ai exception', function (): void {
    Http::fake([
        'api.openai.com/*' => Http::response([
            'error' => [
                'type' => 'api_error',
                'message' => 'Internal server error',
            ],
        ], 200),
    ]);

    (new AssistantAgent)->prompt(
        'Hi',
        provider: 'openai',
    );
})->throws(AiException::class, 'OpenAI Error');

test('failed status response throws ai exception', function (): void {
    Http::fake([
        'api.openai.com/*' => Http::response([
            'id' => 'resp_123',
            'status' => 'failed',
            'model' => 'gpt-5.4',
            'output' => [],
        ], 200),
    ]);

    (new AssistantAgent)->prompt(
        'Hi',
        provider: 'openai',
    );
})->throws(AiException::class, 'OpenAI Error');
