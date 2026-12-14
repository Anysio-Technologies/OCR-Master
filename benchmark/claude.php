<?php

/** Talking to the Claude API: the key, one question about one file, and what it cost. Shared by the test scripts. */

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIException;
use Composer\CaBundle\CaBundle;
use GuzzleHttp\Client as Guzzle;

// USD per million tokens [input, output], checked 2026-12-14. Haiku is for prompts up to 100,000 tokens.
const PRICES = ['claude-haiku-5-5' => [0.10, 0.50], 'claude-sonnet-5-5' => [2.00, 10.00]];
const RM_PER_USD = 4.1;

function stop(string $why): never
{
    fwrite(STDERR, $why.PHP_EOL);
    exit(1);
}

/** The key comes from the environment or from .env in the repo. */
function claude(): Client
{
    $key = getenv('ANTHROPIC_API_KEY') ?: null;
    $env = dirname(__DIR__).'/.env';
    if (! $key && is_file($env) && preg_match('/^\s*ANTHROPIC_API_KEY\s*=\s*["\']?([^"\'\s#]+)/m', file_get_contents($env), $m)) {
        $key = $m[1];
    }
    $key || stop("No API key. Put ANTHROPIC_API_KEY=... in $env");

    return new Client(apiKey: $key, requestOptions: [
        'transporter' => new Guzzle(['timeout' => 300.0, 'verify' => CaBundle::getSystemCaRootBundlePath()]),
        'maxRetries' => 4,
    ]);
}

/** Ask one model to read one image or PDF. Returns the record to save: answer (or null), problem, tokens, seconds. */
function ask(Client $client, string $model, string $effort, string $file, string $prompt, array $schema): array
{
    $start = microtime(true);
    $type = mime_content_type($file);
    $message = $client->messages->create(
        model: $model,
        maxTokens: 16000,
        messages: [['role' => 'user', 'content' => [
            ['type' => $type === 'application/pdf' ? 'document' : 'image', 'source' => [
                'type' => 'base64', 'media_type' => $type, 'data' => base64_encode(file_get_contents($file)),
            ]],
            ['type' => 'text', 'text' => $prompt],
        ]]],
        outputConfig: ['effort' => $effort, 'format' => ['type' => 'json_schema', 'schema' => $schema]],
    );

    $text = '';
    foreach ($message->content as $block) {
        if ($block->type === 'text') {
            $text .= $block->text;
        }
    }
    // Only a normal end gives a whole answer: max_tokens cuts it off and refusal gives none.
    $answer = $message->stopReason === 'end_turn' ? json_decode($text, true) : null;

    return [
        'answer' => $answer,
        'problem' => $answer === null ? "no usable answer (stop reason: {$message->stopReason})" : null,
        'input_tokens' => $message->usage->inputTokens,
        'output_tokens' => $message->usage->outputTokens,
        'seconds' => round(microtime(true) - $start, 1),
    ];
}

/** Most API errors (key, credit, limits) would hit every next file too, so stop. Answers so far are already saved. */
function ask_or_stop(Client $client, string $model, string $effort, string $file, string $prompt, array $schema): array
{
    try {
        return ask($client, $model, $effort, $file, $prompt, $schema);
    } catch (APIException $e) {
        stop('Stopped at '.basename($file).": {$e->getMessage()}\nRun it again to go on from here.");
    }
}

function save_json(string $path, array $data): void
{
    file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

function cost_rm(string $model, array $records): float
{
    [$in, $out] = PRICES[$model];

    return (array_sum(array_column($records, 'input_tokens')) * $in + array_sum(array_column($records, 'output_tokens')) * $out) / 1e6 * RM_PER_USD;
}
