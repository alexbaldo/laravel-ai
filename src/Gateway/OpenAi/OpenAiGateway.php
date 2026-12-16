<?php

namespace Laravel\Ai\Gateway\OpenAi;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Files\StorableFile;
use Laravel\Ai\Contracts\Files\TranscribableAudio;
use Laravel\Ai\Contracts\Gateway\Gateway;
use Laravel\Ai\Contracts\Gateway\StepTextGateway;
use Laravel\Ai\Contracts\Providers\AudioProvider;
use Laravel\Ai\Contracts\Providers\EmbeddingProvider;
use Laravel\Ai\Contracts\Providers\ImageProvider;
use Laravel\Ai\Contracts\Providers\TranscriptionProvider;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Gateway\Concerns\HandlesFailoverErrors;
use Laravel\Ai\Gateway\Concerns\ParsesServerSentEvents;
use Laravel\Ai\Gateway\Concerns\ResolvesAudioFilenames;
use Laravel\Ai\Responses\AudioResponse;
use Laravel\Ai\Responses\Data\GeneratedImage;
use Laravel\Ai\Responses\Data\ImageUsage;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TranscriptionSegment;
use Laravel\Ai\Responses\Data\TranscriptionUsage;
use Laravel\Ai\Responses\Data\Usage;
use Laravel\Ai\Responses\EmbeddingsResponse;
use Laravel\Ai\Responses\ImageResponse;
use Laravel\Ai\Responses\TranscriptionResponse;
use LogicException;

class OpenAiGateway implements Gateway, StepTextGateway
{
    use Concerns\BuildsTextRequests;
    use Concerns\CreatesOpenAiClient;
    use Concerns\GeneratesImagesViaResponses;
    use Concerns\HandlesTextGeneration;
    use Concerns\HandlesTextSteps;
    use Concerns\MapsAttachments;
    use Concerns\MapsMessages;
    use Concerns\MapsTools;
    use Concerns\ParsesTextResponses;
    use HandlesFailoverErrors;
    use ParsesServerSentEvents;
    use ResolvesAudioFilenames;

    public function __construct(protected Dispatcher $events)
    {
        //
    }

    /**
     * {@inheritdoc}
     */
    protected function overloadedStatusCodes(): array
    {
        // OpenAI answers transient failures on its side with a 500 "server_error" that asks to retry.
        return [500, 502, 503, 504, 520, 522, 524];
    }

    /**
     * Generate an image.
     *
     * `providerOptions.moderation` reaches the Responses API `image_generation` tool as is; the
     * Images API branches honor it for `gpt-image*` models (default `low`) and drop it otherwise.
     *
     * @param  array<Image>  $attachments
     * @param  '3:2'|'2:3'|'1:1'|null  $size
     * @param  'low'|'medium'|'high'|null  $quality
     * @param  array<string, mixed>  $providerOptions
     */
    public function generateImage(
        ImageProvider $provider,
        string $model,
        string $prompt,
        array $attachments = [],
        ?string $size = null,
        ?string $quality = null,
        ?int $timeout = null,
        array $providerOptions = [],
    ): ImageResponse {
        return $this->withErrorHandling(
            $provider->name(),
            fn (): ImageResponse => match (true) {
                // At least one non-image attachment: the Images API cannot
                // read documents, but the Responses API `image_generation`
                // tool (GI-A1/GI-A2) can. R2: the two branches below this
                // one are untouched, so this is the only new branch (GI-A3).
                $this->hasNonImageAttachment($attachments) => $this->generateImageViaResponses(
                    $provider, $model, $prompt, $attachments, $size, $quality, $providerOptions['moderation'] ?? null, $timeout,
                ),
                filled($attachments) => $this->buildImageResponse(
                    $this->sendImageEditRequest($provider, $model, $prompt, $attachments, $size, $quality, $timeout, $providerOptions),
                    $provider, $model,
                ),
                default => $this->buildImageResponse(
                    $this->sendImageGenerationRequest($provider, $model, $prompt, $size, $quality, $timeout, $providerOptions),
                    $provider, $model,
                ),
            },
        );
    }

    /**
     * Build an `ImageResponse` from a classic Images API response
     * (`images/generations` or `images/edits`).
     */
    protected function buildImageResponse(Response $response, ImageProvider $provider, string $model): ImageResponse
    {
        $data = $response->json();

        return (new ImageResponse(
            collect($data['data'] ?? [])->map(fn (array $image): GeneratedImage => new GeneratedImage(
                $image['b64_json'] ?? '',
                'image/png',
            )),
            $this->extractImageUsage($data),
            new Meta($provider->name(), $model),
        ))->withRawResponse($response);
    }

    /**
     * Extract usage from an Images API response.
     *
     * The Images API marks output token details as optional; when they are
     * missing, every output token it bills is an image token.
     *
     * `$viaResponses` (GI-A5) is this method's one new branch, for the
     * Responses API `image_generation` tool path (`generateImageViaResponses()`,
     * GI-A3): that response shape is entirely different -- the carrier
     * model's usage and the image tool's usage live in two sibling fields,
     * `usage` and `tool_usage.image_gen`, neither of which is an Images API
     * `usage` object -- so it is delegated to `extractResponsesImageUsage()`
     * rather than shoehorned into the body below. R2: the body below, the
     * Images API branch, is untouched by this addition.
     */
    protected function extractImageUsage(array $data, bool $viaResponses = false): ImageUsage
    {
        if ($viaResponses) {
            return $this->extractResponsesImageUsage($data);
        }

        $usage = $data['usage'] ?? [];
        $modalities = $this->extractModalities($usage);

        if (! isset($usage['output_tokens_details'])) {
            $modalities['output'] = ['text' => 0, 'image' => $usage['output_tokens'] ?? 0];
        }

        return new ImageUsage(
            inputTokens: $usage['input_tokens'] ?? 0,
            outputTokens: $usage['output_tokens'] ?? 0,
            cacheReadInputTokens: $usage['input_tokens_details']['cached_tokens'] ?? null,
            imageInputTokens: $usage['input_tokens_details']['image_tokens'] ?? null,
            imageOutputTokens: isset($usage['output_tokens_details']) ? ($usage['output_tokens_details']['image_tokens'] ?? null) : ($usage['output_tokens'] ?? null),
            modalities: $modalities,
        );
    }

    /**
     * Send an image generation request.
     *
     * @param  array<string, mixed>  $providerOptions
     */
    protected function sendImageGenerationRequest(
        ImageProvider $provider,
        string $model,
        string $prompt,
        ?string $size,
        ?string $quality,
        ?int $timeout,
        array $providerOptions = [],
    ) {
        return $this->client($provider, $timeout ?? 120)->post('images/generations', [
            ...Arr::except($providerOptions, 'moderation'),
            'model' => $model,
            'prompt' => $prompt,
            ...$provider->defaultImageOptions($size, $quality),
            ...(str_starts_with($model, 'gpt-image')
                ? ['moderation' => $providerOptions['moderation'] ?? 'low']
                : []),
        ]);
    }

    /**
     * Send an image edit request with attachments.
     *
     * @param  array<string, mixed>  $providerOptions
     */
    protected function sendImageEditRequest(
        ImageProvider $provider,
        string $model,
        string $prompt,
        array $attachments,
        ?string $size,
        ?string $quality,
        ?int $timeout,
        array $providerOptions = [],
    ) {
        $request = $this->client($provider, $timeout ?? 120);

        $isGptImage = str_starts_with($model, 'gpt-image');
        $field = $isGptImage ? 'image[]' : 'image';

        foreach ($attachments as $attachment) {
            $content = match (true) {
                $attachment instanceof Image && $attachment instanceof StorableFile => $attachment->content(),
                $attachment instanceof UploadedFile => $attachment->get(),
                default => throw new InvalidArgumentException('Unsupported image attachment type ['.get_debug_type($attachment).']'),
            };

            $request = $request->attach($field, $content, 'image.png');
        }

        return $request->post('images/edits', array_merge(Arr::except($providerOptions, 'moderation'), array_filter([
            'model' => $model,
            'prompt' => $prompt,
            ...$provider->defaultImageOptions($size, $quality),
            ...($isGptImage
                ? ['moderation' => $providerOptions['moderation'] ?? 'low']
                : []),
        ])));
    }

    /**
     * Generate audio from the given text.
     *
     * @param  array<string, mixed>  $providerOptions
     */
    public function generateAudio(
        AudioProvider $provider,
        string $model,
        string $text,
        string $voice,
        ?string $instructions = null,
        int $timeout = 30,
        array $providerOptions = [],
    ): AudioResponse {
        $voice = match ($voice) {
            'default-male' => 'ash',
            'default-female' => 'alloy',
            default => str_starts_with($voice, 'voice_') ? ['id' => $voice] : $voice,
        };

        $response = $this->withErrorHandling(
            $provider->name(),
            fn () => $this->client($provider, $timeout)->post('audio/speech', array_merge(['speed' => 1.0], $providerOptions, array_filter([
                'model' => $model,
                'input' => $text,
                'voice' => $voice,
                'response_format' => 'mp3',
                'instructions' => $instructions,
            ]))),
        );

        return new AudioResponse(
            base64_encode($response->body()),
            new Usage,
            new Meta($provider->name(), $model),
            'audio/mpeg',
        );
    }

    /**
     * Generate text from the given audio.
     *
     * @param  array<string, mixed>  $providerOptions
     *
     * @throws LogicException if the model does not support the requested diarization options.
     */
    public function generateTranscription(
        TranscriptionProvider $provider,
        string $model,
        TranscribableAudio $audio,
        ?string $language = null,
        bool $diarize = false,
        int $timeout = 30,
        array $providerOptions = [],
    ): TranscriptionResponse {
        $usesLanguages = str_starts_with($model, 'gpt-transcribe');

        if ($usesLanguages && $diarize) {
            throw new LogicException('OpenAI model ['.$model.'] does not support diarization.');
        }

        if ($diarize && filled($providerOptions['prompt'] ?? null)) {
            throw new LogicException('OpenAI does not support the `prompt` option for diarized transcriptions.');
        }

        if ($provider->driver() === 'openai' && ! $diarize) {
            $model = str_replace('-diarize', '', $model);
        }

        if ($usesLanguages) {
            $languages = Arr::wrap($language ?? $providerOptions['languages'] ?? $providerOptions['language'] ?? []);

            unset($providerOptions['language'], $providerOptions['languages']);

            foreach ($languages as $value) {
                $providerOptions[] = ['name' => 'languages[]', 'contents' => $value];
            }
        }

        $response = $this->withErrorHandling(
            $provider->name(),
            fn () => $this->client($provider, $timeout)
                ->attach('file', $audio->content(), $this->audioFilename($audio), array_filter(['Content-Type' => $audio->mimeType()]))
                ->post('audio/transcriptions', array_merge($providerOptions, array_filter([
                    'model' => $model,
                    'language' => $usesLanguages ? null : $language,
                    'response_format' => $diarize ? 'diarized_json' : 'json',
                    // OpenAI rejects a diarization model outright without this, so a
                    // caller that only asked to diarize gets a 400 rather than a
                    // transcript. Overridable, since it is merged under providerOptions.
                    'chunking_strategy' => $diarize ? ($providerOptions['chunking_strategy'] ?? 'auto') : null,
                ]))),
        );

        $data = $response->json();

        return (new TranscriptionResponse(
            $data['text'] ?? '',
            collect($data['segments'] ?? [])->map(fn (array $segment): TranscriptionSegment => new TranscriptionSegment(
                $segment['text'] ?? '',
                $segment['speaker'] ?? '',
                $segment['start'] ?? 0,
                $segment['end'] ?? 0,
            )),
            new TranscriptionUsage(
                inputTokens: Arr::get($data, 'usage.input_tokens', 0),
                outputTokens: Arr::get($data, 'usage.output_tokens', 0),
                audioSeconds: Arr::get($data, 'usage.seconds') ?? Arr::get($data, 'duration'),
                modalities: $this->extractModalities($data['usage'] ?? []),
            ),
            new Meta($provider->name(), $model),
        ))->withRawResponse($response);
    }

    /**
     * {@inheritdoc}
     */
    public function generateEmbeddings(
        EmbeddingProvider $provider,
        string $model,
        array $inputs,
        int $dimensions,
        int $timeout = 30,
        array $providerOptions = [],
    ): EmbeddingsResponse {
        $response = $this->withErrorHandling(
            $provider->name(),
            fn () => $this->client($provider, $timeout)->post('embeddings', array_merge($providerOptions, [
                'model' => $model,
                'input' => $inputs,
                'dimensions' => $dimensions,
            ])),
        );

        $data = $response->json();

        return (new EmbeddingsResponse(
            collect($data['data'] ?? [])->sortBy('index')->pluck('embedding')->all(),
            new Usage($data['usage']['prompt_tokens'] ?? 0),
            new Meta($provider->name(), $model),
        ))->withRawResponse($response);
    }
}
