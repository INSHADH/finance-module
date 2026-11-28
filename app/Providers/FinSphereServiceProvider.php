<?php

/**
 * FinSphereServiceProvider.php
 * Copyright (c) 2019 james@firefly-iii.org
 *
 * This file is part of Firefly III (https://github.com/firefly-iii).
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */
declare(strict_types=1);

namespace FinSphere\Providers;

use FinSphere\Generator\Chart\Basic\ChartJsGenerator;
use FinSphere\Generator\Chart\Basic\GeneratorInterface;
use FinSphere\Generator\Webhook\MessageGeneratorInterface;
use FinSphere\Generator\Webhook\StandardMessageGenerator;
use FinSphere\Helpers\Attachments\AttachmentHelper;
use FinSphere\Helpers\Attachments\AttachmentHelperInterface;
use FinSphere\Helpers\Fiscal\FiscalHelper;
use FinSphere\Helpers\Fiscal\FiscalHelperInterface;
use FinSphere\Helpers\Report\NetWorth;
use FinSphere\Helpers\Report\NetWorthInterface;
use FinSphere\Helpers\Report\PopupReport;
use FinSphere\Helpers\Report\PopupReportInterface;
use FinSphere\Helpers\Report\ReportHelper;
use FinSphere\Helpers\Report\ReportHelperInterface;
use FinSphere\Helpers\Webhook\Sha3SignatureGenerator;
use FinSphere\Helpers\Webhook\SignatureGeneratorInterface;
use FinSphere\Repositories\AuditLogEntry\ALERepository;
use FinSphere\Repositories\AuditLogEntry\ALERepositoryInterface;
use FinSphere\Repositories\ObjectGroup\ObjectGroupRepository;
use FinSphere\Repositories\ObjectGroup\ObjectGroupRepositoryInterface;
use FinSphere\Repositories\PeriodStatistic\PeriodStatisticRepository;
use FinSphere\Repositories\PeriodStatistic\PeriodStatisticRepositoryInterface;
use FinSphere\Repositories\TransactionType\TransactionTypeRepository;
use FinSphere\Repositories\TransactionType\TransactionTypeRepositoryInterface;
use FinSphere\Repositories\User\UserRepository;
use FinSphere\Repositories\User\UserRepositoryInterface;
use FinSphere\Repositories\UserGroup\UserGroupRepository;
use FinSphere\Repositories\UserGroup\UserGroupRepositoryInterface;
use FinSphere\Repositories\Webhook\WebhookRepository;
use FinSphere\Repositories\Webhook\WebhookRepositoryInterface;
use FinSphere\Services\FinSphere\Update\GitHubUpdateRequest;
use FinSphere\Services\FinSphere\Update\UpdateRequestInterface;
use FinSphere\Services\Password\PwndVerifierV2;
use FinSphere\Services\Password\Verifier;
use FinSphere\Services\Webhook\StandardWebhookSender;
use FinSphere\Services\Webhook\WebhookSenderInterface;
use FinSphere\Support\Amount;
use FinSphere\Support\AppConfiguration;
use FinSphere\Support\Balance;
use FinSphere\Support\ExpandedForm;
use FinSphere\Support\Form\AccountForm;
use FinSphere\Support\Form\CurrencyForm;
use FinSphere\Support\Form\PiggyBankForm;
use FinSphere\Support\Form\RuleForm;
use FinSphere\Support\Navigation;
use FinSphere\Support\Preferences;
use FinSphere\Support\Steam;
use FinSphere\TransactionRules\Engine\CustomExpressionLanguage;
use FinSphere\TransactionRules\Engine\RuleEngineInterface;
use FinSphere\TransactionRules\Engine\SearchRuleEngine;
use FinSphere\TransactionRules\Expressions\ActionExpressionLanguageProvider;
use FinSphere\Validation\FinSphereValidator;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;
use Override;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;

/**
 * Class FinSphereServiceProvider.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
class FinSphereServiceProvider extends ServiceProvider
{
    /**
     * Start provider.
     */
    public function boot(): void
    {
        Validator::resolver(static fn ($translator, $data, $rules, $messages): FinSphereValidator => new FinSphereValidator($translator, $data, $rules, $messages));
    }

    /**
     * Register stuff.
     *
     * @SuppressWarnings("PHPMD.ExcessiveMethodLength")
     */
    #[Override]
    public function register(): void
    {
        $this->app->bind('preferences', static fn (): Preferences => new Preferences());

        $this->app->bind('appconfiguration', static fn (): AppConfiguration => new AppConfiguration());
        $this->app->bind('navigation', static fn (): Navigation => new Navigation());
        $this->app->bind('amount', static fn (): Amount => new Amount());

        $this->app->bind('steam', static fn (): Steam => new Steam());
        $this->app->bind('balance', static fn (): Balance => new Balance());
        $this->app->bind('expandedform', static fn (): ExpandedForm => new ExpandedForm());

        $this->app->bind('accountform', static fn (): AccountForm => new AccountForm());
        $this->app->bind('currencyform', static fn (): CurrencyForm => new CurrencyForm());

        $this->app->bind('piggybankform', static fn (): PiggyBankForm => new PiggyBankForm());

        $this->app->bind('ruleform', static fn (): RuleForm => new RuleForm());

        // chart generator:
        $this->app->bind(GeneratorInterface::class, ChartJsGenerator::class);
        // other generators
        $this->app->bind(UserRepositoryInterface::class, UserRepository::class);
        $this->app->bind(TransactionTypeRepositoryInterface::class, TransactionTypeRepository::class);

        $this->app->bind(AttachmentHelperInterface::class, AttachmentHelper::class);
        $this->app->bind(ALERepositoryInterface::class, ALERepository::class);

        $this->app->bind(static function (Application $app): ObjectGroupRepositoryInterface {
            /** @var ObjectGroupRepository $repository */
            $repository = app(ObjectGroupRepository::class);
            if ($app->auth->check()) {
                $repository->setUser(auth()->user());
            }

            return $repository;
        });

        $this->app->bind(static function (Application $app): PeriodStatisticRepositoryInterface {
            /** @var PeriodStatisticRepository $repository */
            $repository = app(PeriodStatisticRepository::class);
            if ($app->auth->check()) {
                $repository->setUser(auth()->user());
            }

            return $repository;
        });

        $this->app->bind(static function (Application $app): WebhookRepositoryInterface {
            /** @var WebhookRepository $repository */
            $repository = app(WebhookRepository::class);
            if ($app->auth->check()) {
                $repository->setUser(auth()->user());
            }

            return $repository;
        });

        // rule expression language
        $this->app->singleton(static function (): ExpressionLanguage {
            $expressionLanguage = new CustomExpressionLanguage();
            $expressionLanguage->registerProvider(new ActionExpressionLanguageProvider());

            return $expressionLanguage;
        });

        $this->app->bind(static function (Application $app): RuleEngineInterface {
            /** @var SearchRuleEngine $engine */
            $engine = app(SearchRuleEngine::class);
            if ($app->auth->check()) {
                $engine->setUser(auth()->user());
            }

            return $engine;
        });

        $this->app->bind(static function (Application $app): UserGroupRepositoryInterface {
            /** @var UserGroupRepository $repository */
            $repository = app(UserGroupRepository::class);
            if ($app->auth->check()) {
                $repository->setUser(auth()->user());
            }

            return $repository;
        });

        // more generators:
        $this->app->bind(PopupReportInterface::class, PopupReport::class);
        $this->app->bind(ReportHelperInterface::class, ReportHelper::class);
        $this->app->bind(FiscalHelperInterface::class, FiscalHelper::class);
        // $this->app->bind(UpdateRequestInterface::class, UpdateRequest::class);
        $this->app->bind(UpdateRequestInterface::class, GitHubUpdateRequest::class);

        // webhooks:
        $this->app->bind(MessageGeneratorInterface::class, StandardMessageGenerator::class);
        $this->app->bind(SignatureGeneratorInterface::class, Sha3SignatureGenerator::class);
        $this->app->bind(WebhookSenderInterface::class, StandardWebhookSender::class);

        // password verifier thing
        $this->app->bind(Verifier::class, PwndVerifierV2::class);

        // net worth thing.
        $this->app->bind(NetWorthInterface::class, NetWorth::class);
    }
}
