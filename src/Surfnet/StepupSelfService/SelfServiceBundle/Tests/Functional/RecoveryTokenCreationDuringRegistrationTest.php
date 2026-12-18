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

namespace Surfnet\StepupSelfService\SelfServiceBundle\Tests\Functional;

use Surfnet\StepupSelfService\SelfServiceBundle\Exception\LogicException;
use Surfnet\StepupSelfService\SelfServiceBundle\Tests\TestDouble\Middleware\FakeMiddleware;

/**
 * Creating a recovery token without authentication is only acceptable in the very first self-asserted token (SAT)
 * registration of an identity. After that, the identity has to prove it is the owner (step-up or recovery token).
 */
class RecoveryTokenCreationDuringRegistrationTest extends FunctionalTestCase
{
    private const SAFE_STORE = '/second-factor/' . self::SECOND_FACTOR_ID . '/safe-store';
    private const SMS = '/second-factor/' . self::SECOND_FACTOR_ID . '/sms';
    private const SMS_PROVE = '/recovery-token/' . self::SECOND_FACTOR_ID . '/prove-sms-possession';
    private const CHOOSE_TYPE = '/second-factor/' . self::SECOND_FACTOR_ID . '/new-recovery-token';

    /**
     * @dataProvider registrationRoutes
     */
    public function test_a_first_time_identity_may_create_a_recovery_token(string $path): void
    {
        $this->loginAsIdentity();
        $this->middleware
            ->mayRegisterSelfAssertedTokens(true)
            ->possessedSelfAssertedToken(false)
            ->withRecoveryTokens([])
            ->withVerifiedSecondFactors([self::SECOND_FACTOR_ID]);

        $this->client->request('GET', $path);

        // The SMS proof of possession first needs a challenge, so it sends the identity back to request one
        self::assertContains($this->client->getResponse()->getStatusCode(), [200, 302]);
        self::assertSame([], $this->middleware->commandNames());
    }

    /**
     * @dataProvider registrationRoutes
     */
    public function test_an_identity_that_possessed_a_sat_may_not_create_a_recovery_token_without_authentication(
        string $path
    ): void {
        $this->loginAsIdentity();
        // The SAT was revoked and with it the recovery tokens: nothing is left that proves ownership
        $this->middleware
            ->mayRegisterSelfAssertedTokens(true)
            ->possessedSelfAssertedToken(true)
            ->withRecoveryTokens([])
            ->withVerifiedSecondFactors([self::SECOND_FACTOR_ID]);

        $this->client->catchExceptions(true);
        $this->client->request('GET', $path);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->middleware->commandNames());
    }

    /**
     * @dataProvider registrationRoutes
     */
    public function test_an_identity_that_is_not_allowed_to_register_a_sat_may_not_create_a_recovery_token(
        string $path
    ): void {
        $this->loginAsIdentity();
        $this->middleware
            ->mayRegisterSelfAssertedTokens(false)
            ->possessedSelfAssertedToken(false)
            ->withRecoveryTokens([])
            ->withVerifiedSecondFactors([self::SECOND_FACTOR_ID]);

        $this->client->catchExceptions(true);
        $this->client->request('GET', $path);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->middleware->commandNames());
    }

    public function test_a_second_recovery_token_may_not_be_added_during_registration(): void
    {
        $this->loginAsIdentity();
        $this->middleware
            ->mayRegisterSelfAssertedTokens(true)
            ->possessedSelfAssertedToken(false)
            ->withRecoveryTokens([FakeMiddleware::recoveryToken('rt-1', 'sms')])
            ->withVerifiedSecondFactors([self::SECOND_FACTOR_ID]);

        $this->expectException(LogicException::class);

        $this->client->request('GET', self::SAFE_STORE);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function registrationRoutes(): iterable
    {
        yield 'choose recovery token type' => [self::CHOOSE_TYPE];
        yield 'safe-store' => [self::SAFE_STORE];
        yield 'sms challenge' => [self::SMS];
        yield 'sms proof of possession' => [self::SMS_PROVE];
    }
}
