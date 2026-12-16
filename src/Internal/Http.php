<?php

declare(strict_types=1);

namespace Origello\Internal;

use Origello\Origello;

/**
 * One try: a POST to Origello with ext-curl.
 *
 * @internal
 */
final class Http
{
    /**
     * Sends body to url, and returns the answer. Never throws: without an
     * answer, status is 0 and error says why.
     */
    public static function post(string $url, string $body, string $apiKey, int $timeoutMs): Answer
    {
        $retryAfter = null;
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $apiKey,
                'User-Agent: origello-php/' . Origello::VERSION,
                // Without this, curl asks for a 100 Continue before a body
                // over 1 KiB, and waits a second for it.
                'Expect:',
            ],
            CURLOPT_RETURNTRANSFER => true,
            // A 3xx is an answer: following it would turn the POST into a GET.
            CURLOPT_FOLLOWLOCATION => false,
            // From the start of the try to the end of the answer's body.
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            // Timeouts under a second need it with the system's resolver.
            CURLOPT_NOSIGNAL => true,
            // A new connection for every try: curl sends a request again on
            // its own when a kept-alive connection turns out closed.
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$retryAfter): int {
                if (stripos($line, 'retry-after:') === 0) {
                    $retryAfter = trim(substr($line, strlen('retry-after:')));
                }
                return strlen($line);
            },
        ]);

        $text = curl_exec($curl);
        if (!is_string($text)) {
            $reason = curl_errno($curl) === CURLE_OPERATION_TIMEDOUT
                ? 'no answer within ' . ($timeoutMs / 1000) . ' seconds'
                : curl_error($curl);
            return new Answer(0, null, null, "{$url} can't be reached: {$reason}");
        }

        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $json = json_decode($text);
        $error = '';
        if ($status < 200 || $status >= 300) {
            $error = $json instanceof \stdClass && isset($json->error) && is_string($json->error)
                ? $json->error
                : "{$url} answered {$status}. Is the host right?";
        }
        return new Answer($status, $json, $retryAfter, $error);
    }
}
