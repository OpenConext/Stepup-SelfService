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

use Surfnet\StepupMiddlewareClientBundle\Identity\Dto\Identity;
use Surfnet\StepupSelfService\SelfServiceBundle\Security\Authentication\AuthenticatedIdentity;
use Surfnet\StepupSelfService\SelfServiceBundle\Tests\TestDouble\Middleware\FakeMiddleware;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Base for tests that send real HTTP requests through the kernel (firewall, session, routing, forms, controllers,
 * services). Only the Middleware HTTP API is replaced, see FakeMiddleware.
 */
abstract class FunctionalTestCase extends WebTestCase
{
    protected const SECOND_FACTOR_ID = 'second-factor-1';

    protected KernelBrowser $client;
    protected FakeMiddleware $middleware;

    protected function setUp(): void
    {
        $this->middleware = FakeMiddleware::reset();
        $this->client = static::createClient([], ['HTTPS' => 'on']);
        // Surface application errors as failing tests instead of as a rendered error page
        $this->client->catchExceptions(false);
    }

    protected function loginAsIdentity(): Identity
    {
        $identity = new Identity();
        $identity->id = 'identity-1';
        $identity->nameId = 'name-id-1';
        $identity->institution = 'institution-a.example.com';
        $identity->email = 'user@institution-a.example.com';
        $identity->commonName = 'Test User';
        $identity->preferredLocale = 'en_GB';

        // Building the session needs a current request (the hosted SAML entities are derived from it), which
        // does not exist yet when logging in before the first request
        $requestStack = static::getContainer()->get('request_stack');
        $requestStack->push(Request::create('https://selfservice.dev.openconext.local/'));
        $this->client->loginUser(new AuthenticatedIdentity($identity), 'saml_based');

        $requestStack->pop();

        return $identity;
    }
}
