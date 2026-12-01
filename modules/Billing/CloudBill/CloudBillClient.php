<?php

declare(strict_types=1);

namespace Modules\Billing\CloudBill;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Sleep;

/**
 * The only way this platform talks to CloudBill (design pack §3: only the Billing module calls it).
 *
 * Bearer API key, JSON, `Idempotency-Key` on writes that need it, and retries for requests that are safe to repeat
 * (GET, or a write carrying an Idempotency-Key) on network errors, 429 and 502–504, honouring a short Retry-After.
 * Every failure becomes a CloudBillException carrying CloudBill's stable error `code` and field errors.
 */
final readonly class CloudBillClient
{
    private const array RETRY_STATUSES = [429, 502, 503, 504];

    public function __construct(
        private HttpFactory $http,
        private string $baseUrl,
        private ?string $apiKey,
        private int $timeoutSeconds = 15,
        private int $attempts = 3,
        private int $maxRetryAfterSeconds = 5,
    ) {}

    public function isConfigured(): bool
    {
        return $this->apiKey !== null && $this->apiKey !== '';
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed> the decoded JSON body
     */
    public function get(string $path, array $query = []): array
    {
        return $this->send('GET', $path, $query, null);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function post(string $path, array $body = [], ?string $idempotencyKey = null): array
    {
        return $this->send('POST', $path, $body, $idempotencyKey);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function patch(string $path, array $body, ?string $idempotencyKey = null): array
    {
        return $this->send('PATCH', $path, $body, $idempotencyKey);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function put(string $path, array $body): array
    {
        return $this->send('PUT', $path, $body, null);
    }

    /** A document's raw bytes (invoice and credit note PDFs). Safe to repeat, so retried like a GET. */
    public function download(string $path): string
    {
        if (! $this->isConfigured()) {
            throw new CloudBillException(0, 'not_configured', 'No CloudBill API key is configured (CLOUDBILL_API_KEY).');
        }
        try {
            $response = $this->http->withToken((string) $this->apiKey)->accept('application/pdf')->timeout($this->timeoutSeconds * 2)
                ->retry(max(1, $this->attempts), 200, throw: false)->get($this->baseUrl.'/api/v1/'.ltrim($path, '/'));
        } catch (ConnectionException $exception) {
            throw new CloudBillException(0, 'unreachable', 'CloudBill could not be reached: '.$exception->getMessage());
        }

        return $response->successful() ? $response->body() : throw $this->error($response, $this->retryAfter($response));
    }

    /** @return array<string, mixed> */
    public function delete(string $path): array
    {
        return $this->send('DELETE', $path, [], null);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, array $data, ?string $idempotencyKey): array
    {
        if (! $this->isConfigured()) {
            throw new CloudBillException(0, 'not_configured', 'No CloudBill API key is configured (CLOUDBILL_API_KEY).');
        }
        $retryable = $method === 'GET' || $method === 'PUT' || $idempotencyKey !== null;
        $url = $this->baseUrl.'/api/v1/'.ltrim($path, '/');

        for ($attempt = 1; ; $attempt++) {
            $last = $attempt >= max(1, $this->attempts) || ! $retryable;
            $request = $this->http->withToken((string) $this->apiKey)->acceptJson()->asJson()->timeout($this->timeoutSeconds)
                ->withHeaders($idempotencyKey === null ? [] : ['Idempotency-Key' => $idempotencyKey]);
            try {
                $response = $method === 'GET' ? $request->get($url, $data) : $request->send($method, $url, ['json' => $data]);
            } catch (ConnectionException $exception) {
                if ($last) {
                    throw new CloudBillException(0, 'unreachable', 'CloudBill could not be reached: '.$exception->getMessage());
                }
                Sleep::for($attempt * 200)->milliseconds();

                continue;
            }

            if ($response->successful()) {
                return is_array($json = $response->json()) ? $json : [];
            }
            $retryAfter = $this->retryAfter($response);
            if (! $last && in_array($response->status(), self::RETRY_STATUSES, true) && ($retryAfter ?? 0) <= $this->maxRetryAfterSeconds) {
                $retryAfter === null ? Sleep::for($attempt * 200)->milliseconds() : Sleep::for($retryAfter)->seconds();

                continue;
            }

            throw $this->error($response, $retryAfter);
        }
    }

    private function retryAfter(Response $response): ?int
    {
        $value = $response->header('Retry-After');

        return is_numeric($value) ? max(0, (int) $value) : null;
    }

    /** CloudBill errors: RFC 9457 problem details with a stable `code` and `errors: [{field, message}]` for 422. */
    private function error(Response $response, ?int $retryAfter): CloudBillException
    {
        $body = $response->json();
        $body = is_array($body) ? $body : [];
        $fields = [];
        foreach (is_array($body['errors'] ?? null) ? $body['errors'] : [] as $error) {
            if (is_array($error) && is_string($error['field'] ?? null) && is_string($error['message'] ?? null)) {
                $fields[$error['field']][] = $error['message'];
            }
        }
        $message = is_string($body['detail'] ?? null) ? $body['detail'] : (is_string($body['title'] ?? null) ? $body['title'] : 'CloudBill answered '.$response->status().'.');

        return new CloudBillException($response->status(), is_string($body['code'] ?? null) ? $body['code'] : 'http_'.$response->status(), $message, $fields, $retryAfter);
    }
}
