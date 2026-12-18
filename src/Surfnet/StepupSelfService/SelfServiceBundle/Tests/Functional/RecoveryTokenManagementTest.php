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

class RecoveryTokenManagementTest extends FunctionalTestCase
{
    public function test_an_sms_recovery_token_cannot_be_completed_without_step_up(): void
    {
        $this->loginAsIdentity();
        $this->middleware
            ->mayRegisterSelfAssertedTokens(true)
            ->possessedSelfAssertedToken(true)
            ->withRecoveryTokens([]);

        $this->client->request('GET', '/recovery-token/prove-sms-possession');

        self::assertResponseRedirects('/overview');
        self::assertSame([], $this->middleware->commandNames());
    }

    public function test_a_recovery_token_can_be_deleted_without_authentication(): void
    {
        $this->loginAsIdentity();
        $this->middleware
            ->mayRegisterSelfAssertedTokens(true)
            ->possessedSelfAssertedToken(true)
            ->withRecoveryTokens([FakeMiddleware::recoveryToken('rt-1', 'sms')]);

        $crawler = $this->client->request('GET', '/recovery-token/delete/rt-1');
        self::assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('button[name="ss_revoke_recovery_token[delete]"]')->form());

        self::assertResponseRedirects();
        self::assertSame(['Identity:RevokeOwnRecoveryToken'], $this->middleware->commandNames());
    }
}
