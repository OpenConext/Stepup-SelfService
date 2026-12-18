<?php

declare(strict_types = 1);

/**
 * Copyright 2024 SURFnet B.V.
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

namespace Surfnet\StepupSelfService\SelfServiceBundle\Tests\Security\Authentication\EventSubscriber;

use PHPUnit\Framework\TestCase;
use Surfnet\StepupSelfService\SelfServiceBundle\Security\Authentication\EventSubscriber\ResetRecoveryTokenStateOnLoginListener;
use Surfnet\StepupSelfService\SelfServiceBundle\Service\SelfAssertedTokens\RecoveryTokenState;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

class ResetRecoveryTokenStateOnLoginListenerTest extends TestCase
{
    public function test_recovery_token_state_of_an_earlier_login_does_not_survive_a_new_login(): void
    {
        $requestStack = new RequestStack();
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $requestStack->push($request);
        $state = new RecoveryTokenState($requestStack);

        $state->setStepUpGiven('identity-1');
        $state->tokenCreatedDuringSecondFactorRegistration('rt-1');
        $state->startStepUpRequest('request-1');
        $state->setReturnTo('ss_recovery_token_sms', []);

        (new ResetRecoveryTokenStateOnLoginListener($state))->onLoginSuccess();

        self::assertFalse($state->getStepUpGiven('identity-1'));
        self::assertFalse($state->wasRecoveryTokenCreatedDuringSecondFactorRegistration('rt-1'));
        self::assertFalse($state->hasStepUpRequest());
        self::assertNull($request->getSession()->get('recovery_token_return_to'));
    }
}
