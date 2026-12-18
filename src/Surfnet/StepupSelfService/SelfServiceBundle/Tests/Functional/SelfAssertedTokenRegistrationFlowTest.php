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

use Surfnet\StepupSelfService\SelfServiceBundle\Tests\TestDouble\Middleware\FakeMiddleware;

/**
 * Walks through the first self-asserted token (SAT) registration with a safe-store recovery token, using one real
 * session: the browser state (session flag, flash messages) and what Middleware receives are both verified.
 */
class SelfAssertedTokenRegistrationFlowTest extends FunctionalTestCase
{
    private const PROMISE = 'Identity:PromiseSafeStoreSecretTokenPossession';
    private const PROVE_PHONE = 'Identity:ProvePhoneRecoveryTokenPossession';
    private const REGISTER = 'Identity:RegisterSelfAssertedSecondFactor';

    protected function setUp(): void
    {
        parent::setUp();
        $this->loginAsIdentity();
        $this->middleware
            ->mayRegisterSelfAssertedTokens(true)
            ->possessedSelfAssertedToken(false)
            ->withRecoveryTokens([])
            ->withVerifiedSecondFactors([self::SECOND_FACTOR_ID]);
    }

    public function test_the_only_recovery_token_created_in_the_registration_does_not_need_authentication_once(): void
    {
        $recoveryTokenId = $this->promiseSafeStoreSecret();

        $this->client->request('GET', $this->registrationUrl($recoveryTokenId));

        self::assertResponseRedirects('/overview');
        self::assertSame([self::PROMISE, self::REGISTER], $this->middleware->commandNames());
        $registration = $this->middleware->commandPayloads(self::REGISTER)[0];
        self::assertSame(self::SECOND_FACTOR_ID, $registration['second_factor_id']);
        self::assertSame($recoveryTokenId, $registration['authoring_recovery_token_id']);
        self::assertSame(
            ['ss.self_asserted_tokens.second_factor.vetting.alert.successful'],
            $this->flashes('success')
        );

        // The exemption is spent: the same URL now asks for the password of the recovery token
        $this->client->request('GET', $this->registrationUrl($recoveryTokenId));

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form input[type=password]');
        self::assertSame([self::PROMISE, self::REGISTER], $this->middleware->commandNames());
    }

    public function test_authentication_is_required_when_the_identity_has_another_recovery_token(): void
    {
        $recoveryTokenId = $this->promiseSafeStoreSecret();
        // Another recovery token appears, so the new one is no longer proof that this is the first registration
        $this->middleware->withRecoveryTokens([
            FakeMiddleware::recoveryToken($recoveryTokenId, 'safe-store'),
            FakeMiddleware::recoveryToken('rt-other', 'sms'),
        ]);

        $this->client->request('GET', $this->registrationUrl($recoveryTokenId));

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form input[type=password]');
        self::assertSame([self::PROMISE], $this->middleware->commandNames());
    }

    public function test_the_exemption_does_not_apply_to_a_recovery_token_that_was_not_just_created(): void
    {
        $this->promiseSafeStoreSecret();
        $this->middleware->withRecoveryTokens([FakeMiddleware::recoveryToken('rt-other', 'safe-store')]);

        $this->client->request('GET', $this->registrationUrl('rt-other'));

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form input[type=password]');
        self::assertSame([self::PROMISE], $this->middleware->commandNames());
    }

    public function test_the_only_sms_recovery_token_created_in_the_registration_does_not_need_authentication_once(): void
    {
        $recoveryTokenId = $this->createSmsRecoveryToken();

        $this->client->request('GET', $this->registrationUrl($recoveryTokenId));

        // The exemption is used for the registration, no new OTP is requested
        self::assertResponseRedirects('/overview');
        self::assertSame([self::PROVE_PHONE, self::REGISTER], $this->middleware->commandNames());
        $registration = $this->middleware->commandPayloads(self::REGISTER)[0];
        self::assertSame($recoveryTokenId, $registration['authoring_recovery_token_id']);
        self::assertSame(['ss.self_asserted_tokens.second_factor.alert.successful'], $this->flashes('success'));

        // The exemption is spent: the identity has to authenticate with an OTP now
        $this->client->request('GET', $this->registrationUrl($recoveryTokenId));

        self::assertResponseRedirects(
            $this->registrationUrl($recoveryTokenId) . '/authenticate'
        );
        self::assertSame([self::PROVE_PHONE, self::REGISTER], $this->middleware->commandNames());
    }

    public function test_an_sms_recovery_token_needs_authentication_when_the_identity_has_another_recovery_token(): void
    {
        $recoveryTokenId = $this->createSmsRecoveryToken();
        $this->middleware->withRecoveryTokens([
            FakeMiddleware::recoveryToken($recoveryTokenId, 'sms'),
            FakeMiddleware::recoveryToken('rt-other', 'safe-store'),
        ]);

        $this->client->request('GET', $this->registrationUrl($recoveryTokenId));

        self::assertResponseRedirects($this->registrationUrl($recoveryTokenId) . '/authenticate');
        self::assertSame([self::PROVE_PHONE], $this->middleware->commandNames());
    }

    /**
     * Sends the SMS challenge and proves possession with the real forms (the OTP itself is accepted without
     * checking it) and returns the id of the recovery token that was created.
     */
    private function createSmsRecoveryToken(): string
    {
        $crawler = $this->client->request('GET', '/second-factor/' . self::SECOND_FACTOR_ID . '/sms');
        self::assertResponseIsSuccessful();
        $form = $crawler->filterXPath('//form[.//input[@type="tel"]]')->form();
        $form[$crawler->filter('form input[type=tel]')->attr('name')] = '612345678';
        $this->client->submit($form);
        self::assertResponseRedirects('/recovery-token/' . self::SECOND_FACTOR_ID . '/prove-sms-possession');

        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $form = $crawler->filterXPath('//form[.//input[@type="text"]]')->form();
        $form[$crawler->filter('form input[type=text]')->attr('name')] = '12345678';
        $this->client->submit($form);
        self::assertResponseRedirects('/second-factor/' . self::SECOND_FACTOR_ID . '/self-asserted-token-registration');

        $payloads = $this->middleware->commandPayloads(self::PROVE_PHONE);
        self::assertCount(1, $payloads);

        return $payloads[0]['recovery_token_id'];
    }

    /**
     * Submits the real form of the safe-store step and returns the id of the recovery token that was created.
     */
    private function promiseSafeStoreSecret(): string
    {
        $crawler = $this->client->request('GET', '/second-factor/' . self::SECOND_FACTOR_ID . '/safe-store');
        self::assertResponseIsSuccessful();

        $form = $crawler->filterXPath('//form[.//input[@type="checkbox"]]')->form();
        $form[$crawler->filter('form input[type=checkbox]')->attr('name')]->tick();
        $this->client->submit($form);

        self::assertResponseRedirects('/second-factor/' . self::SECOND_FACTOR_ID . '/self-asserted-token-registration');
        $payloads = $this->middleware->commandPayloads(self::PROMISE);
        self::assertCount(1, $payloads);

        return $payloads[0]['recovery_token_id'];
    }

    private function registrationUrl(string $recoveryTokenId): string
    {
        return sprintf(
            '/second-factor/%s/self-asserted-token-registration/%s',
            self::SECOND_FACTOR_ID,
            $recoveryTokenId
        );
    }

    /** @return list<string> */
    private function flashes(string $type): array
    {
        return $this->client->getRequest()->getSession()->getFlashBag()->peek($type);
    }
}
