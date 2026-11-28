<?php

/**
 * DeleteController.php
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

namespace FinSphere\Http\Controllers\Recurring;

use FinSphere\Http\Controllers\Controller;
use FinSphere\Models\Recurrence;
use FinSphere\Repositories\Recurring\RecurringRepositoryInterface;
use FinSphere\Support\Facades\Preferences;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Class DeleteController
 */
final class DeleteController extends Controller
{
    private RecurringRepositoryInterface $repository;

    /**
     * DeleteController constructor.
     */
    public function __construct()
    {
        parent::__construct();

        // translations:
        $this->middleware(function ($request, $next) {
            app('view')->share('mainTitleIcon', 'bi-paint-bucket');
            app('view')->share('title', (string) trans('finsphere.recurrences'));

            $this->repository = app(RecurringRepositoryInterface::class);

            return $next($request);
        });
    }

    /**
     * Delete a recurring transaction form.
     *
     * @return Factory|View
     */
    public function delete(Recurrence $recurrence): Factory|\Illuminate\Contracts\View\View
    {
        $subTitle        = (string) trans('finsphere.delete_recurring', ['title' => $recurrence->title]);
        // put previous url in session
        $this->rememberPreviousUrl('recurrences.delete.url');

        $journalsCreated = $this->repository->getTransactions($recurrence)->count();

        return view('recurring.delete', ['recurrence' => $recurrence, 'subTitle' => $subTitle, 'journalsCreated' => $journalsCreated]);
    }

    /**
     * Destroy the recurring transaction.
     */
    public function destroy(RecurringRepositoryInterface $repository, Request $request, Recurrence $recurrence): RedirectResponse
    {
        $repository->destroy($recurrence);
        $request->session()->flash('success', (string) trans('finsphere.recurrence_deleted', ['title' => $recurrence->title]));
        Preferences::mark();

        return redirect($this->getPreviousUrl('recurrences.delete.url'));
    }
}
