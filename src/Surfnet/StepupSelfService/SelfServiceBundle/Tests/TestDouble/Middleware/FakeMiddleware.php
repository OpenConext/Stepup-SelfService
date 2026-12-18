<?php

/**
 * Copyright 2026 SURFnet bv
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *     http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 */

namespace Surfnet\StepupSelfService\SelfServiceBundle\Tests\TestDouble\Middleware;

use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * In-memory stand-in for the Middleware HTTP API. It is the only thing the functional tests replace: everything
 * between the browser request and the HTTP call to Middleware is the real application.
 *
 * Read requests are answered from the configured state, command requests are recorded so tests can assert on what
 * the application asked Middleware to do. A request that is not expected fails the test loudly.
 */
final class FakeMiddleware
{
    private static ?self $instance = null;

    /** @var array<string, mixed> */
    private array $state = [];

    /** @var list<array{name: string, payload: array}> */
    private array $commands = [];

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    public static function reset(): self
    {
        self::$instance = new self();
        return self::$instance;
    }

    public function mayRegisterSelfAssertedTokens(bool $allowed): self
    {
        $this->state['mayRegisterSat'] = $allowed;
        return $this;
    }

    /** True when the identity possessed a self-asserted token at some point (also after revoking it) */
    public function possessedSelfAssertedToken(bool $possessed): self
    {
        $this->state['mayRegisterRt'] = $possessed;
        return $this;
    }

    /** @return array<string, string> a recovery token as Middleware serialises it */
    public static function recoveryToken(string $id, string $type): array
    {
        return [
            'id' => $id,
            'type' => $type,
            'status' => 'active',
            'recovery_method_identifier' => '+31 (0) 612345678',
            'identity_id' => 'identity-1',
            'email' => 'user@institution-a.example.com',
            'institution' => 'institution-a.example.com',
            'name' => 'Test User',
        ];
    }

    /** @param list<array<string, string>> $recoveryTokens as returned by self::recoveryToken() */
    public function withRecoveryTokens(array $recoveryTokens): self
    {
        $this->state['recoveryTokens'] = $recoveryTokens;
        return $this;
    }

    /** @param list<string> $secondFactorIds the verified (not yet vetted) second factors of the identity */
    public function withVerifiedSecondFactors(array $secondFactorIds): self
    {
        $this->state['verifiedSecondFactors'] = $secondFactorIds;
        return $this;
    }

    /** @return list<array> the payloads of all commands with the given name that were sent to Middleware */
    public function commandPayloads(string $name): array
    {
        return array_values(array_column(
            array_filter($this->commands, static fn (array $command): bool => $command['name'] === $name),
            'payload'
        ));
    }

    /** @return list<string> the names of the commands that were sent to Middleware */
    public function commandNames(): array
    {
        return array_column($this->commands, 'name');
    }

    public function __invoke(RequestInterface $request): FulfilledPromise
    {
        $path = $request->getUri()->getPath();
        $method = $request->getMethod();

        if ($method === 'POST') {
            return $this->command($request);
        }

        if (str_contains($path, '/authorization/may-register-self-asserted-tokens/')) {
            return $this->authorization($this->require('mayRegisterSat', $request));
        }
        if (str_contains($path, '/authorization/may-register-recovery-tokens/')) {
            return $this->authorization($this->require('mayRegisterRt', $request));
        }
        if (preg_match('#/recovery_token/([^/]+)$#', $path, $matches) === 1) {
            foreach ($this->require('recoveryTokens', $request) as $token) {
                if ($token['id'] === $matches[1]) {
                    return $this->json($token);
                }
            }
            return $this->json([], 404);
        }
        if (str_ends_with($path, '/recovery_tokens')) {
            return $this->collection($this->require('recoveryTokens', $request));
        }

        if (str_ends_with($path, '/verified-second-factors-of-identity')) {
            return $this->collection(
                array_map($this->verifiedSecondFactor(...), $this->require('verifiedSecondFactors', $request))
            );
        }
        if (preg_match('#/verified-second-factor/([^/]+)$#', $path, $matches) === 1) {
            return in_array($matches[1], $this->require('verifiedSecondFactors', $request), true)
                ? $this->json($this->verifiedSecondFactor($matches[1]))
                : $this->json([], 404);
        }

        throw new RuntimeException(sprintf('FakeMiddleware: unexpected %s request to "%s"', $method, $request->getUri()));
    }

    private function command(RequestInterface $request): FulfilledPromise
    {
        $body = json_decode((string)$request->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->commands[] = ['name' => $body['command']['name'], 'payload' => $body['command']['payload']];

        // Like Middleware, proving possession of a secret or phone results in an active recovery token
        $recoveryTokenTypes = [
            'Identity:PromiseSafeStoreSecretTokenPossession' => 'safe-store',
            'Identity:ProvePhoneRecoveryTokenPossession' => 'sms',
        ];
        if (isset($recoveryTokenTypes[$body['command']['name']])) {
            $this->state['recoveryTokens'][] = self::recoveryToken(
                $body['command']['payload']['recovery_token_id'],
                $recoveryTokenTypes[$body['command']['name']]
            );
        }

        return $this->json(['command' => $body['command']['uuid'], 'processed_by' => 'fake-middleware']);
    }

    /** @return array<string, string> */
    private function verifiedSecondFactor(string $id): array
    {
        return [
            'id' => $id,
            'type' => 'demo_gssp',
            'second_factor_identifier' => 'identifier-' . $id,
            'registration_code' => 'REGCODE1',
            'registration_requested_at' => '2026-12-16T10:00:00+00:00',
            'identity_id' => 'identity-1',
            'institution' => 'institution-a.example.com',
            'common_name' => 'Test User',
        ];
    }

    private function collection(array $items): FulfilledPromise
    {
        return $this->json([
            'collection' => ['total_items' => count($items), 'page' => 1, 'page_size' => 1000],
            'items' => $items,
            'filters' => [],
        ]);
    }

    private function authorization(bool $allowed): FulfilledPromise
    {
        // Middleware answers the HTTP request with 200 and reports the decision in the body
        return $this->json(['code' => $allowed ? 200 : 403, 'errors' => []]);
    }

    private function require(string $key, RequestInterface $request): mixed
    {
        if (!array_key_exists($key, $this->state)) {
            throw new RuntimeException(
                sprintf('FakeMiddleware: "%s" is not configured, needed for %s', $key, $request->getUri())
            );
        }
        return $this->state[$key];
    }

    private function json(array $data, int $status = 200): FulfilledPromise
    {
        return new FulfilledPromise(
            new Response($status, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR))
        );
    }
}
