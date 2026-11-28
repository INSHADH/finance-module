<?php

/**
 * ShowController.php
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

namespace FinSphere\Http\Controllers\Budget;

use Carbon\Carbon;
use FinSphere\Enums\TransactionTypeEnum;
use FinSphere\Exceptions\FinSphereException;
use FinSphere\Helpers\Collector\GroupCollectorInterface;
use FinSphere\Http\Controllers\Controller;
use FinSphere\Models\Budget;
use FinSphere\Models\BudgetLimit;
use FinSphere\Models\TransactionJournal;
use FinSphere\Repositories\Budget\BudgetRepositoryInterface;
use FinSphere\Repositories\Journal\JournalRepositoryInterface;
use FinSphere\Support\Facades\Preferences;
use FinSphere\Support\Http\Controllers\AugumentData;
use FinSphere\Support\Http\Controllers\PeriodOverview;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

/**
 * Class ShowController
 */
final class ShowController extends Controller
{
    use AugumentData;
    use PeriodOverview;

    protected JournalRepositoryInterface $journalRepos;
    private BudgetRepositoryInterface $repository;

    /**
     * ShowController constructor.
     */
    public function __construct()
    {
        app('view')->share('showCategory', true);
        parent::__construct();
        $this->middleware(function ($request, $next) {
            app('view')->share('title', (string) trans('finsphere.budgets'));
            app('view')->share('mainTitleIcon', 'bi-pie-chart');
            $this->journalRepos = app(JournalRepositoryInterface::class);
            $this->repository   = app(BudgetRepositoryInterface::class);

            return $next($request);
        });
    }

    /**
     * Show transactions without a budget.
     *
     * @return Factory|View
     *
     * @throws ContainerExceptionInterface
     * @throws FinSphereException
     * @throws NotFoundExceptionInterface
     */
    public function noBudget(Request $request, ?Carbon $start = null, ?Carbon $end = null): Factory|\Illuminate\Contracts\View\View
    {
        $start ??= session('start');
        $end   ??= session('end');

        /** @var Carbon $start */
        /** @var Carbon $end */
        $subTitle  = trans('finsphere.without_budget_between', [
            'start' => $start->isoFormat($this->monthAndDayFormat),
            'end'   => $end->isoFormat($this->monthAndDayFormat),
        ]);

        // get first journal ever to set off the budget period overview.
        $first     = $this->journalRepos->firstNull();
        $firstDate = $first instanceof TransactionJournal ? $first->date : $start;
        $periods   = $this->getNoModelPeriodOverview('budget', $firstDate, $end);
        $page      = (int) $request->input('page');
        $page      = clamp($page, 1, 2 ** 16);
        $pageSize  = (int) Preferences::get('listPageSize', 50)->data;

        /** @var GroupCollectorInterface $collector */
        $collector = app(GroupCollectorInterface::class);
        $collector
            ->setRange($start, $end)
            ->setTypes([TransactionTypeEnum::WITHDRAWAL->value])
            ->setLimit($pageSize)
            ->setPage($page)
            ->withoutBudget()
            ->withAccountInformation()
            ->withCategoryInformation()
        ;
        $groups    = $collector->getPaginatedGroups();
        $groups->setPath(route('budgets.no-budget'));

        return view('budgets.no-budget', ['groups' => $groups, 'subTitle' => $subTitle, 'periods' => $periods, 'start' => $start, 'end' => $end]);
    }

    /**
     * Shows ALL transactions without a budget.
     *
     * @return Factory|View
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function noBudgetAll(Request $request): Factory|\Illuminate\Contracts\View\View
    {
        $subTitle  = (string) trans('finsphere.all_journals_without_budget');
        $first     = $this->journalRepos->firstNull();
        $start     = $first instanceof TransactionJournal ? $first->date : new Carbon();
        $end       = today(config('app.timezone'));
        $page      = (int) $request->input('page');
        $page      = clamp($page, 1, 2 ** 16);
        $pageSize  = (int) Preferences::get('listPageSize', 50)->data;

        /** @var GroupCollectorInterface $collector */
        $collector = app(GroupCollectorInterface::class);
        $collector
            ->setRange($start, $end)
            ->setTypes([TransactionTypeEnum::WITHDRAWAL->value])
            ->setLimit($pageSize)
            ->setPage($page)
            ->withoutBudget()
            ->withAccountInformation()
            ->withCategoryInformation()
        ;
        $groups    = $collector->getPaginatedGroups();
        $groups->setPath(route('budgets.no-budget-all'));

        return view('budgets.no-budget', ['groups' => $groups, 'subTitle' => $subTitle, 'start' => $start, 'end' => $end]);
    }

    /**
     * Show a single budget.
     *
     * @return Factory|View
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function show(Request $request, Budget $budget): Factory|\Illuminate\Contracts\View\View
    {
        /** @var Carbon $allStart */
        $allStart    = session('first', today(config('app.timezone'))->startOfYear());
        $allEnd      = today();
        $page        = (int) $request->input('page');
        $page        = clamp($page, 1, 2 ** 16);
        $pageSize    = (int) Preferences::get('listPageSize', 50)->data;
        $limits      = $this->getLimits($budget, $allStart, $allEnd);
        $repetition  = null;
        $attachments = $this->repository->getAttachments($budget);

        // collector:
        /** @var GroupCollectorInterface $collector */
        $collector   = app(GroupCollectorInterface::class);
        $collector
            ->setRange($allStart, $allEnd)
            ->setBudget($budget)
            ->withAccountInformation()
            ->setLimit($pageSize)
            ->setPage($page)
            ->withBudgetInformation()
            ->withCategoryInformation()
        ;
        $groups      = $collector->getPaginatedGroups();
        $groups->setPath(route('budgets.show', [$budget->id]));

        $subTitle    = (string) trans('finsphere.all_journals_for_budget', ['name' => $budget->name]);

        return view('budgets.show', [
            'limits'      => $limits,
            'attachments' => $attachments,
            'budget'      => $budget,
            'budgetLimit' => null,
            'repetition'  => $repetition,
            'groups'      => $groups,
            'subTitle'    => $subTitle,
        ]);
    }

    /**
     * Show a single budget by a budget limit.
     *
     * @return Factory|View
     *
     * @throws FinSphereException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function showByBudgetLimit(Request $request, Budget $budget, BudgetLimit $budgetLimit): Factory|\Illuminate\Contracts\View\View
    {
        if ($budgetLimit->budget->id !== $budget->id) {
            throw new FinSphereException('This budget limit is not part of this budget.');
        }

        $currencySymbol = $budgetLimit->transactionCurrency->symbol;
        $page           = (int) $request->input('page');
        $page           = clamp($page, 1, 2 ** 16);
        $pageSize       = (int) Preferences::get('listPageSize', 50)->data;
        $subTitle       = trans('finsphere.budget_in_period', [
            'name'     => $budget->name,
            'start'    => $budgetLimit->start_date->isoFormat($this->monthAndDayFormat),
            'end'      => $budgetLimit->end_date->isoFormat($this->monthAndDayFormat),
            'currency' => $budgetLimit->transactionCurrency->name,
        ]);
        if ($this->convertToPrimary) {
            $currencySymbol = $this->primaryCurrency->symbol;
        }

        // collector:
        /** @var GroupCollectorInterface $collector */
        $collector      = app(GroupCollectorInterface::class);

        $collector
            ->setRange($budgetLimit->start_date, $budgetLimit->end_date)
            ->withAccountInformation()
            ->setBudget($budget)
            ->setLimit($pageSize)
            ->setPage($page)
            ->withBudgetInformation()
            ->withCategoryInformation()
        ;
        $groups         = $collector->getPaginatedGroups();
        $groups->setPath(route('budgets.show.limit', [$budget->id, $budgetLimit->id]));

        /** @var Carbon $start */
        $start          = session('first', today(config('app.timezone'))->startOfYear());
        $end            = today(config('app.timezone'));
        $attachments    = $this->repository->getAttachments($budget);
        $limits         = $this->getLimits($budget, $start, $end);

        return view('budgets.show', [
            'limits'         => $limits,
            'attachments'    => $attachments,
            'budget'         => $budget,
            'budgetLimit'    => $budgetLimit,
            'groups'         => $groups,
            'subTitle'       => $subTitle,
            'currencySymbol' => $currencySymbol,
        ]);
    }
}
