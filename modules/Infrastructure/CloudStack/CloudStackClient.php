<?php

declare(strict_types=1);

namespace Modules\Infrastructure\CloudStack;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Modules\Infrastructure\Contracts\ProviderError;

/**
 * CloudStack's API (signed requests, docs: "Signing API Requests"): parameters sorted, URL-encoded, lower-cased and
 * signed with HMAC-SHA1 of the secret key. Errors come back as CloudStack's own message (ProviderError).
 */
final readonly class CloudStackClient
{
    public function __construct(
        private Http $http,
        private string $endpoint,
        private string $apiKey,
        #[\SensitiveParameter] private string $secretKey,
        private int $timeoutSeconds = 30,
        /** @var array{account: string, domainid: string}|null who what this client creates belongs to (a domain admin acting for an account) */
        private ?array $owner = null,
        /** the account's project what this client creates goes in (null: the account itself) */
        private ?string $projectId = null,
    ) {}

    /** Commands creating what a project can own: given the project instead of the account when the client acts in one. */
    private const array PROJECT_OWNED = ['createCondition', 'createAutoScaleVmProfile', 'registerTemplate', 'registerIso', 'getUploadParamsForTemplate', 'getUploadParamsForIso', 'deployVirtualMachine', 'createVolume', 'createNetwork', 'createVPC', 'associateIpAddress', 'registerSSHKeyPair', 'listSSHKeyPairs', 'resetSSHKeyForVirtualMachine', 'createAffinityGroup', 'createSecurityGroup'];

    /** Parameters naming one resource: a list by them that finds nothing looks in the domain's projects too. */
    private const array REFERENCES = ['id', 'autoscalevmgroupid', 'virtualmachineid', 'networkid', 'associatednetworkid', 'vpcid', 'ipaddressid', 'publicipid', 'volumeid'];

    /** Commands that create something owned by an account: given the owner when the client acts for one. */
    // An autoscale group's conditions and machine profile too: CloudStack wants them in its load balancer's account
    // (its policies follow their conditions, the group its load balancer).
    private const array OWNED = ['createCondition', 'createAutoScaleVmProfile', 'registerTemplate', 'registerIso', 'getUploadParamsForTemplate', 'getUploadParamsForIso', 'deployVirtualMachine', 'createVolume', 'createNetwork', 'createVPC', 'associateIpAddress', 'createVpnCustomerGateway',
        'addVpnUser', 'removeVpnUser', 'listVpnUsers', 'registerSSHKeyPair', 'listSSHKeyPairs', 'resetSSHKeyForVirtualMachine', 'createProject', 'createAffinityGroup', 'createSecurityGroup'];

    /** The same client creating resources for an account of the domain (CloudStack's account + domainid). */
    public function withOwner(string $account, string $domainId): self
    {
        return new self($this->http, $this->endpoint, $this->apiKey, $this->secretKey, $this->timeoutSeconds, ['account' => $account, 'domainid' => $domainId]);
    }

    /** The same client creating in a project of its account (CloudStack's projectid, in place of account + domainid). */
    public function inProject(string $projectId): self
    {
        return new self($this->http, $this->endpoint, $this->apiKey, $this->secretKey, $this->timeoutSeconds, $this->owner, $projectId);
    }

    /**
     * Calls a command and returns its response object (e.g. listzonesresponse's content).
     *
     * @param  array<string, scalar|null>  $params
     * @return array<string, mixed>
     */
    public function call(string $command, array $params = [], bool $post = false): array
    {
        if ($this->projectId !== null && in_array($command, self::PROJECT_OWNED, true)) {
            $params = ['projectid' => $this->projectId, ...$params];
        } elseif ($this->owner !== null && in_array($command, self::OWNED, true)) {
            $params = [...$this->owner, ...$params];
        }
        $params = array_filter(['command' => $command, 'response' => 'json', 'apikey' => $this->apiKey, ...$params], static fn (mixed $v): bool => $v !== null && $v !== '');
        $params = array_map(static fn (mixed $v): string => is_bool($v) ? ($v ? 'true' : 'false') : (string) $v, $params);
        ksort($params);
        $query = implode('&', array_map(static fn (string $k, string $v): string => $k.'='.self::encode($v), array_keys($params), $params));
        $signature = base64_encode(hash_hmac('sha1', strtolower($query), $this->secretKey, true));
        $request = $this->http->timeout($this->timeoutSeconds)->acceptJson();
        try {
            $response = $post
                ? $request->asForm()->post($this->endpoint, [...$params, 'signature' => $signature])
                : $request->get($this->endpoint.'?'.$query.'&signature='.rawurlencode($signature));
        } catch (ConnectionException $exception) {
            throw new ProviderError('CloudStack could not be reached: '.$exception->getMessage(), 0, $exception);
        }
        $body = $response->json();
        $content = is_array($body) ? (reset($body) ?: []) : [];
        if (! is_array($content)) {
            $content = [];
        }
        if (isset($content['errortext'])) {
            $code = (int) ($content['errorcode'] ?? $response->status());
            throw new ProviderError(match ($code) {
                401 => 'CloudStack refused these API keys.',
                432 => "{$command} is not available to these keys (it needs a root administrator).",
                default => (string) $content['errortext'],
            }, $code);
        }
        if ($response->failed()) {
            throw new ProviderError("CloudStack answered HTTP {$response->status()} to {$command}.", $response->status());
        }

        /** @var array<string, mixed> $content */
        return $content;
    }

    /**
     * A list command's items, all pages (CloudStack pages at 500 by default).
     *
     * @param  array<string, scalar|null>  $params
     * @return list<array<string, mixed>>
     */
    public function list(string $command, string $key, array $params = []): array
    {
        $items = [];
        for ($page = 1; $page <= 20; $page++) {
            $content = $this->call($command, [...$params, 'page' => $page, 'pagesize' => 500]);
            $chunk = is_array($content[$key] ?? null) ? array_values(array_filter($content[$key], 'is_array')) : [];
            $items = [...$items, ...$chunk];
            if (count($chunk) < 500) {
                break;
            }
        }

        // CloudStack lists a project's resources only when asked for projects: projectid=-1 (all of them) for most
        // lists; addresses of a project's network or VPC only by that very project (seen on CloudStack 4.21).
        if ($items === [] && ! isset($params['projectid']) && array_intersect(self::REFERENCES, array_keys(array_filter($params, static fn (mixed $v): bool => $v !== null && $v !== ''))) !== []) {
            $items = $this->list($command, $key, [...$params, 'projectid' => '-1']);
            $parent = match (true) {
                $items !== [] => null,
                isset($params['vpcid']) => ['listVPCs', 'vpc', (string) $params['vpcid']],
                isset($params['associatednetworkid']) || isset($params['networkid']) => ['listNetworks', 'network', (string) ($params['associatednetworkid'] ?? $params['networkid'])],
                default => null,
            };
            $project = $parent === null ? null : ($this->list($parent[0], $parent[1], ['id' => $parent[2], 'listall' => true, 'projectid' => '-1'])[0]['projectid'] ?? null);
            if (is_string($project) && $project !== '') {
                $items = $this->list($command, $key, [...$params, 'projectid' => $project]);
            }
        }

        /** @var list<array<string, mixed>> $items */
        return $items;
    }

    /**
     * A value encoded as CloudStack signs it (Java's URLEncoder, spaces as %20): "*" stays as it is and "~" is encoded,
     * unlike PHP's rawurlencode. A cron expression's "*" otherwise breaks the signature.
     */
    private static function encode(string $value): string
    {
        return str_replace(['%2A', '~'], ['*', '%7E'], rawurlencode($value));
    }
}
