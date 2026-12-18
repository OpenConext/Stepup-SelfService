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

namespace Surfnet\StepupSelfService\SelfServiceBundle\Tests\Controller;

use Exception;
use Mockery as m;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Surfnet\SamlBundle\Entity\IdentityProvider;
use Surfnet\SamlBundle\Entity\ServiceProvider;
use Surfnet\SamlBundle\Http\PostBinding;
use Surfnet\SamlBundle\Http\RedirectBinding;
use Surfnet\SamlBundle\Monolog\SamlAuthenticationLogger;
use Surfnet\StepupBundle\Service\LoaResolutionService;
use Surfnet\StepupMiddlewareClient\Identity\Dto\RecoveryToken;
use Surfnet\StepupMiddlewareClient\Service\ExecutionResult;
use Surfnet\StepupMiddlewareClientBundle\Identity\Dto\Identity;
use Surfnet\StepupMiddlewareClientBundle\Identity\Service\RecoveryTokenService as MiddlewareRecoveryTokenService;
use Surfnet\StepupSelfService\SelfServiceBundle\Controller\RecoveryTokenController;
use Surfnet\StepupSelfService\SelfServiceBundle\Security\Authentication\AuthenticatedIdentity;
use Surfnet\StepupSelfService\SelfServiceBundle\Service\SecondFactorService;
use Surfnet\StepupSelfService\SelfServiceBundle\Service\SelfAssertedTokens\AuthenticationRequestFactory;
use Surfnet\StepupSelfService\SelfServiceBundle\Service\SelfAssertedTokens\RecoveryTokenConfig;
use Surfnet\StepupSelfService\SelfServiceBundle\Service\SelfAssertedTokens\RecoveryTokenService;
use Surfnet\StepupSelfService\SelfServiceBundle\Service\SelfAssertedTokens\RecoveryTokenState;
use Surfnet\StepupSelfService\SelfServiceBundle\Service\SelfAssertedTokens\SafeStoreService;
use Surfnet\StepupSelfService\SelfServiceBundle\Service\SmsRecoveryTokenService;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBag;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

class RecoveryTokenControllerTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const RECOVERY_TOKEN_ID = 'rt-1';

    private SafeStoreService&MockInterface $safeStoreService;
    private SmsRecoveryTokenService&MockInterface $smsService;
    private PostBinding&MockInterface $postBinding;
    private RecoveryTokenState $state;
    private RecoveryTokenController $controller;

    protected function setUp(): void
    {
        $identity = new Identity();
        $identity->id = 'identity-1';

        $recoveryToken = new RecoveryToken();
        $recoveryToken->recoveryTokenId = self::RECOVERY_TOKEN_ID;
        $recoveryToken->type = 'sms';
        $middlewareRecoveryTokens = m::mock(MiddlewareRecoveryTokenService::class);
        $middlewareRecoveryTokens->shouldReceive('findAllFor')->andReturn(['sms' => $recoveryToken]);
        $middlewareRecoveryTokens->shouldReceive('findOne')->andReturn($recoveryToken);

        $this->safeStoreService = m::mock(SafeStoreService::class);
        $this->postBinding = m::mock(PostBinding::class);
        $this->smsService = m::mock(SmsRecoveryTokenService::class);

        $requestStack = new RequestStack();
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage(), null, new FlashBag()));
        $requestStack->push($request);

        $this->state = new RecoveryTokenState($requestStack);

        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(
            new UsernamePasswordToken(new AuthenticatedIdentity($identity), 'main', ['ROLE_USER'])
        );
        $router = m::mock(RouterInterface::class);
        $router->shouldReceive('generate')->andReturnUsing(
            static fn (string $route): string => '/' . $route
        );
        $this->controller = new RecoveryTokenController(
            new RecoveryTokenService(
                $middlewareRecoveryTokens,
                $this->safeStoreService,
                $this->state,
                new RecoveryTokenConfig(true, true),
                new NullLogger(),
            ),
            $this->safeStoreService,
            m::mock(SecondFactorService::class),
            $this->smsService,
            m::mock(LoaResolutionService::class),
            m::mock(AuthenticationRequestFactory::class),
            m::mock(RedirectBinding::class),
            $this->postBinding,
            m::mock(ServiceProvider::class),
            m::mock(IdentityProvider::class),
            new SamlAuthenticationLogger(new NullLogger()),
            new NullLogger(),
        );
        $this->controller->setContainer(new ServiceLocator([
            'security.token_storage' => static fn () => $tokenStorage,
            'request_stack' => static fn () => $requestStack,
            'router' => static fn () => $router,
        ]));
    }

    public function test_step_up_given_by_another_identity_does_not_count(): void
    {
        $this->state->setStepUpGiven('identity-2');

        $response = $this->controller->proveSmsPossession(new Request());

        self::assertSame('/ss_second_factor_list', $response->headers->get('Location'));
    }

    public function test_step_up_is_not_given_when_the_saml_response_is_invalid(): void
    {
        $this->state->startStepUpRequest('request-1');
        $this->state->setReturnTo(RecoveryTokenState::RECOVERY_TOKEN_RETURN_TO_CREATE_SMS, []);
        $this->postBinding->shouldReceive('processResponse')->andThrow(new Exception('Invalid response'));

        $response = $this->controller->stepUpConsumeAssertion(new Request());

        self::assertFalse($this->state->getStepUpGiven('identity-1'));
        self::assertSame('/ss_second_factor_list', $response->headers->get('Location'));
    }

    public function test_sms_recovery_token_cannot_be_completed_without_step_up(): void
    {
        $this->smsService->shouldNotReceive('hasSmsVerificationState');
        $this->smsService->shouldNotReceive('provePossession');

        $response = $this->controller->proveSmsPossession(new Request());

        self::assertSame('/ss_second_factor_list', $response->headers->get('Location'));
    }
}
