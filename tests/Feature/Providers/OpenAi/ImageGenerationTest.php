<?php

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Image;

beforeEach(function (): void {
    config(['ai.providers.openai' => [
        ...config('ai.providers.openai'),
        'key' => 'test-key',
    ]]);
});

function fakeOpenAiImageResponse(): PromiseInterface
{
    return Http::response([
        'data' => [[
            'b64_json' => base64_encode('fake-image'),
        ]],
    ]);
}

test('the raw HTTP response is exposed on the image response', function (): void {
    Http::fake(['*' => fakeOpenAiImageResponse()]);

    $response = Image::of('A red apple')->generate(provider: 'openai', model: 'gpt-image-1');

    expect($response->raw)->toBeInstanceOf(Response::class)
        ->and($response->raw->json('data.0.b64_json'))->toBe(base64_encode('fake-image'));
});

test('image request does not include quality when not specified', function (): void {
    Http::fake([
        '*' => fakeOpenAiImageResponse(),
    ]);

    Image::of('A red apple')->generate(provider: 'openai', model: 'dall-e-2');

    Http::assertSent(function (Request $request): bool {
        $body = json_decode($request->body(), true);

        return $body['model'] === 'dall-e-2'
            && ! array_key_exists('quality', $body);
    });
});

test('image request does not include moderation for non gpt-image models', function (): void {
    Http::fake([
        '*' => fakeOpenAiImageResponse(),
    ]);

    Image::of('A red apple')->generate(provider: 'openai', model: 'dall-e-3');

    Http::assertSent(function (Request $request): bool {
        $body = json_decode($request->body(), true);

        return $body['model'] === 'dall-e-3'
            && ! array_key_exists('moderation', $body);
    });
});

test('image request includes moderation low for gpt-image models', function (): void {
    Http::fake([
        '*' => fakeOpenAiImageResponse(),
    ]);

    Image::of('A red apple')->generate(provider: 'openai', model: 'gpt-image-1');

    Http::assertSent(function (Request $request): bool {
        $body = json_decode($request->body(), true);

        return $body['model'] === 'gpt-image-1'
            && $body['moderation'] === 'low';
    });
});

test('image request moderation can be set through provider options for gpt-image models', function (): void {
    Http::fake([
        '*' => fakeOpenAiImageResponse(),
    ]);

    Image::of('A red apple')
        ->withProviderOptions(['moderation' => 'auto'])
        ->generate(provider: 'openai', model: 'gpt-image-1');

    Http::assertSent(function (Request $request): bool {
        $body = json_decode($request->body(), true);

        return $body['model'] === 'gpt-image-1'
            && $body['moderation'] === 'auto';
    });
});

test('image request includes quality when explicitly specified', function (): void {
    Http::fake([
        '*' => fakeOpenAiImageResponse(),
    ]);

    Image::of('A red apple')->quality('high')->generate(provider: 'openai', model: 'dall-e-3');

    Http::assertSent(function (Request $request): bool {
        $body = json_decode($request->body(), true);

        return $body['quality'] === 'high'
            && ! array_key_exists('moderation', $body);
    });
});

test('image request includes size when specified', function (): void {
    Http::fake([
        '*' => fakeOpenAiImageResponse(),
    ]);

    Image::of('A red apple')->square()->generate(provider: 'openai', model: 'gpt-image-1');

    Http::assertSent(function (Request $request): bool {
        $body = json_decode($request->body(), true);

        return $body['size'] === '1024x1024';
    });
});

test('image request does not include size when not specified', function (): void {
    Http::fake([
        '*' => fakeOpenAiImageResponse(),
    ]);

    Image::of('A red apple')->generate(provider: 'openai', model: 'gpt-image-1');

    Http::assertSent(function (Request $request): bool {
        $body = json_decode($request->body(), true);

        return ! array_key_exists('size', $body);
    });
});

test('image response includes usage tokens when returned by gpt-image', function (): void {
    Http::fake([
        '*' => Http::response([
            'data' => [[
                'b64_json' => base64_encode('fake-image'),
            ]],
            'usage' => [
                'input_tokens' => 41,
                'output_tokens' => 1024,
                'input_tokens_details' => [
                    'text_tokens' => 41,
                    'image_tokens' => 0,
                ],
            ],
        ]),
    ]);

    $response = Image::of('A red apple')->generate(provider: 'openai', model: 'gpt-image-1');

    expect($response->usage->inputTokens)->toBe(41)
        ->and($response->usage->outputTokens)->toBe(1024);
});

test('image response reports cached tokens within the input tokens', function (): void {
    Http::fake([
        '*' => Http::response([
            'data' => [[
                'b64_json' => base64_encode('fake-image'),
            ]],
            'usage' => [
                'input_tokens' => 100,
                'output_tokens' => 1024,
                'input_tokens_details' => [
                    'cached_tokens' => 30,
                    'text_tokens' => 70,
                ],
            ],
        ]),
    ]);

    $response = Image::of('A red apple')->generate(provider: 'openai', model: 'gpt-image-1');

    expect($response->usage->inputTokens)->toBe(100)
        ->and($response->usage->cacheReadInputTokens)->toBe(30)
        ->and($response->usage->outputTokens)->toBe(1024);
});

test('image response defaults to zero usage when not returned by dalle', function (): void {
    Http::fake([
        '*' => fakeOpenAiImageResponse(),
    ]);

    $response = Image::of('A red apple')->generate(provider: 'openai', model: 'dall-e-3');

    expect($response->usage->inputTokens)->toBe(0)
        ->and($response->usage->outputTokens)->toBe(0);
});

test('image usage attributes output tokens to the image modality without output details', function (): void {
    Http::fake(['*' => Http::response([
        'data' => [[
            'b64_json' => base64_encode('fake-image'),
        ]],
        'usage' => [
            'total_tokens' => 1156,
            'input_tokens' => 100,
            'output_tokens' => 1056,
            'input_tokens_details' => [
                'text_tokens' => 93,
                'image_tokens' => 7,
            ],
        ],
    ])]);

    $response = Image::of('A red apple')->generate(provider: 'openai', model: 'gpt-image-2');

    expect($response->usage->breakdown()['input_tokens'])->toBe(['text' => 93, 'image' => 7])
        ->and($response->usage->breakdown()['output_tokens'])->toBe(['image' => 1056])
        ->and($response->usage->inputTokens)->toBe(100)
        ->and($response->usage->outputTokens)->toBe(1056);
});

test('image usage honors output token details when present', function (): void {
    Http::fake(['*' => Http::response([
        'data' => [[
            'b64_json' => base64_encode('fake-image'),
        ]],
        'usage' => [
            'total_tokens' => 964,
            'input_tokens' => 792,
            'output_tokens' => 172,
            'input_tokens_details' => [
                'text_tokens' => 792,
                'image_tokens' => 0,
            ],
            'output_tokens_details' => [
                'text_tokens' => 14,
                'image_tokens' => 158,
            ],
        ],
    ])]);

    $response = Image::of('A red apple')->generate(provider: 'openai', model: 'gpt-image-2');

    expect($response->usage->breakdown()['output_tokens'])->toBe(['text' => 14, 'image' => 158])
        ->and($response->usage->inputTokens)->toBe(792)
        ->and($response->usage->outputTokens)->toBe(172);
});

test('image generation request omits response_format for dall-e models', function (): void {
    Http::fake([
        '*' => fakeOpenAiImageResponse(),
    ]);

    Image::of('A red apple')->generate(provider: 'openai', model: 'dall-e-3');

    Http::assertSent(function (Request $request): bool {
        $body = json_decode($request->body(), true);

        return ! array_key_exists('response_format', $body);
    });
});

test('image generation request omits response_format for gpt-image models', function (): void {
    Http::fake([
        '*' => fakeOpenAiImageResponse(),
    ]);

    Image::of('A red apple')->generate(provider: 'openai', model: 'gpt-image-1');

    Http::assertSent(function (Request $request): bool {
        $body = json_decode($request->body(), true);

        return ! array_key_exists('response_format', $body);
    });
});

test('image rate limit response throws rate limited exception', function (): void {
    Http::fake([
        'api.openai.com/*' => Http::response([
            'error' => [
                'type' => 'rate_limit_error',
                'message' => 'Rate limit exceeded',
            ],
        ], 429),
    ]);

    Image::of('A red apple')->generate(provider: 'openai', model: 'gpt-image-1');
})->throws(RateLimitedException::class);

test('image overloaded response throws provider overloaded exception', function (): void {
    Http::fake([
        'api.openai.com/*' => Http::response([
            'error' => [
                'type' => 'server_error',
                'message' => 'The server is currently overloaded. Please try again later.',
            ],
        ], 503),
    ]);

    Image::of('A red apple')->generate(provider: 'openai', model: 'gpt-image-1');
})->throws(ProviderOverloadedException::class);

test('image http error response throws request exception', function (): void {
    Http::fake([
        'api.openai.com/*' => Http::response([
            'error' => [
                'type' => 'invalid_request_error',
                'message' => 'Invalid model',
            ],
        ], 400),
    ]);

    Image::of('A red apple')->generate(provider: 'openai', model: 'gpt-image-1');
})->throws(RequestException::class);

test('image response reports the image token details returned by gpt-image', function (): void {
    Http::fake([
        '*' => Http::response([
            'data' => [[
                'b64_json' => base64_encode('fake-image'),
            ]],
            'usage' => [
                'input_tokens' => 187,
                'output_tokens' => 1481,
                'input_tokens_details' => [
                    'text_tokens' => 41,
                    'image_tokens' => 146,
                ],
                'output_tokens_details' => [
                    'text_tokens' => 209,
                    'image_tokens' => 1272,
                ],
            ],
        ]),
    ]);

    $response = Image::of('A red apple')->generate(provider: 'openai', model: 'gpt-image-1');

    expect($response->usage->imageInputTokens)->toBe(146)
        ->and($response->usage->imageOutputTokens)->toBe(1272);
});

test('image response leaves the image token details null when dalle omits them', function (): void {
    Http::fake([
        '*' => fakeOpenAiImageResponse(),
    ]);

    $response = Image::of('A red apple')->generate(provider: 'openai', model: 'dall-e-3');

    expect($response->usage->imageInputTokens)->toBeNull()
        ->and($response->usage->imageOutputTokens)->toBeNull();
});
