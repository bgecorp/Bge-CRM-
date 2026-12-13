<?php

namespace App\Services\Assistant;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\RateLimitException;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Thin wrapper over the Anthropic PHP SDK's Messages API. Requests and responses
 * use the API's own block format (snake_case arrays) so history can be stored as
 * JSON and sent back exactly as it was received.
 */
class ClaudeClient
{
    private Client $client;

    public function __construct(string $apiKey)
    {
        $this->client = new Client(apiKey: $apiKey);
    }

    /**
     * @param  array<int, array<string, mixed>>  $messages  stored history, API block format
     * @param  array<int, array<string, mixed>>  $tools  empty = no tools
     * @param  array{model?: string, effort?: string, max_tokens?: int}  $options  overrides the assistant's defaults
     * @return array{content: array<int, array<string, mixed>>, stop_reason: string|null}
     */
    public function send(string $system, array $tools, array $messages, array $options = []): array
    {
        $params = [
            'model' => $options['model'] ?? config('assistant.model'),
            'maxTokens' => $options['max_tokens'] ?? config('assistant.max_tokens'),
            'system' => [['type' => 'text', 'text' => $system]],
            'messages' => $messages,
            'outputConfig' => ['effort' => $options['effort'] ?? config('assistant.effort')],
            // Cache the system prompt, tools and history between steps.
            'cacheControl' => ['type' => 'ephemeral'],
            // If the model declines for policy reasons, the API retries on its default fallback model.
            'fallbacks' => 'default',
            'betas' => ['server-side-fallback-2026-07-01'],
        ];
        if ($tools) {
            $params['tools'] = $tools;
        }

        try {
            try {
                $response = $this->client->beta->messages->create(...$params);
            } catch (BadRequestException $e) {
                // Claude ties each thinking block to the conversation that produced it. If something
                // earlier in the request changed since (the instructions, an older message), it refuses
                // the whole request. The documented way out is to send it once more without the
                // thinking blocks; the texts and tool calls stay. The API names no error code for this,
                // only this sentence.
                $without = self::withoutThinking($messages);
                if (! str_contains($e->getMessage(), 'bound to a different conversation') || $without === $messages) {
                    throw $e;
                }
                Log::warning('Claude refused replayed thinking; the request was sent again without thinking blocks');
                $response = $this->client->beta->messages->create(...['messages' => $without] + $params);
            }
        } catch (AuthenticationException) {
            throw new RuntimeException('The Claude API key was refused. Check ANTHROPIC_API_KEY in backend/.env.');
        } catch (RateLimitException) {
            throw new RuntimeException('Claude is busy or your usage limit was reached. Wait a minute and try again.');
        } catch (APIStatusException $e) {
            throw new RuntimeException('Claude API error: '.$e->getMessage());
        } catch (APIConnectionException) {
            throw new RuntimeException('Could not reach the Claude API. Check the internet connection.');
        }

        return [
            // Every block (thinking, text, tool calls, fallback markers) is kept exactly as returned.
            'content' => json_decode(json_encode($response->content), true),
            'stop_reason' => $response->stopReason,
        ];
    }

    /**
     * The same messages without their thinking blocks. A message that held nothing else is left
     * as it was, since a message cannot be empty.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<int, array<string, mixed>>
     */
    public static function withoutThinking(array $messages): array
    {
        return array_map(function (array $message) {
            if (! is_array($message['content'] ?? null)) {
                return $message;
            }
            $kept = array_values(array_filter($message['content'], fn ($block) => ! in_array($block['type'] ?? null, ['thinking', 'redacted_thinking'], true)));

            if ($kept !== []) {
                $message['content'] = $kept;
            }

            return $message;
        }, $messages);
    }
}
