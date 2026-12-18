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

namespace Surfnet\StepupSelfService\SelfServiceBundle\Tests\TestDouble\Factory;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use Surfnet\StepupSelfService\SelfServiceBundle\Tests\TestDouble\Middleware\FakeMiddleware;

/**
 * Builds Guzzle clients that talk to the FakeMiddleware instead of a real Middleware, for functional tests.
 */
class FakeMiddlewareGuzzleFactory
{
    public static function create(string $baseUri): Client
    {
        return new Client([
            'base_uri' => $baseUri,
            'handler' => HandlerStack::create(static fn ($request) => FakeMiddleware::instance()($request)),
        ]);
    }
}
