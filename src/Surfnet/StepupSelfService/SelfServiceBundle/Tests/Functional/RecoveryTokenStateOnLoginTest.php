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

use Surfnet\StepupSelfService\SelfServiceBundle\Security\Authentication\AuthenticatedIdentity;
use Surfnet\StepupSelfService\SelfServiceBundle\Security\Authentication\SamlAuthenticator;
use Surfnet\StepupSelfService\SelfServiceBundle\Service\SelfAssertedTokens\RecoveryTokenState;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Symfony keeps the session data on login, so a login in an existing session must reset the recovery token state.
 */
class RecoveryTokenStateOnLoginTest extends FunctionalTestCase
{
    public function test_step_up_given_before_a_new_login_in_the_same_session_does_not_count_after_it(): void
    {
        $identity = $this->loginAsIdentity();
        $this->middleware
            ->mayRegisterSelfAssertedTokens(true)
            ->possessedSelfAssertedToken(true)
            ->withRecoveryTokens([]);

        // Start the session (this request is refused without step-up) and give step-up in it
        $this->client->request('GET', '/recovery-token/prove-sms-possession');
        $request = $this->client->getRequest();
        $session = $request->getSession();
        $session->set('recovery_token_step_up_given', $identity->id);
        $session->save();

        // With step-up the SMS proof of possession form is shown
        $this->client->request('GET', '/recovery-token/prove-sms-possession');
        self::assertResponseIsSuccessful();

        // A new login is started in the same session
        $request = $this->client->getRequest();
        $requestStack = static::getContainer()->get('request_stack');
        $request->getSession()->start();
        $requestStack->push($request);
        static::getContainer()->get('event_dispatcher')->dispatch(
            new LoginSuccessEvent(
                static::getContainer()->get(SamlAuthenticator::class),
                new SelfValidatingPassport(new UserBadge('name-id-1', fn() => new AuthenticatedIdentity($identity))),
                new UsernamePasswordToken(new AuthenticatedIdentity($identity), 'saml_based', []),
                $request,
                null,
                'saml_based',
            ),
        );
        $request->getSession()->save();
        $requestStack->pop();

        // Without step-up the identity is sent back
        $this->client->request('GET', '/recovery-token/prove-sms-possession');
        self::assertResponseRedirects('/overview');
    }
}
