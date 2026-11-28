<?php

/**
 * EditController.php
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

use FinSphere\Enums\RecurrenceRepetitionWeekend;
use FinSphere\Exceptions\FinSphereException;
use FinSphere\Helpers\Attachments\AttachmentHelperInterface;
use FinSphere\Http\Controllers\Controller;
use FinSphere\Http\Requests\RecurrenceFormRequest;
use FinSphere\Models\Recurrence;
use FinSphere\Models\RecurrenceRepetition;
use FinSphere\Repositories\Bill\BillRepositoryInterface;
use FinSphere\Repositories\Budget\BudgetRepositoryInterface;
use FinSphere\Repositories\Recurring\RecurringRepositoryInterface;
use FinSphere\Support\Facades\ExpandedForm;
use FinSphere\Support\Facades\Preferences;
use FinSphere\Support\JsonApi\Enrichments\RecurringEnrichment;
use FinSphere\Transformers\RecurrenceTransformer;
use FinSphere\User;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * Class EditController
 */
final class EditController extends Controller
{
    private AttachmentHelperInterface $attachments;
    private BillRepositoryInterface $billRepository;
    private BudgetRepositoryInterface $budgetRepos;
    private RecurringRepositoryInterface $repository;

    /**
     * EditController constructor.
     */
    public function __construct()
    {
        parent::__construct();

        // translations:
        $this->middleware(function ($request, $next) {
            app('view')->share('mainTitleIcon', 'bi-paint-bucket');
            app('view')->share('title', (string) trans('finsphere.recurrences'));
            app('view')->share('subTitle', (string) trans('finsphere.recurrences'));

            $this->repository     = app(RecurringRepositoryInterface::class);
            $this->budgetRepos    = app(BudgetRepositoryInterface::class);
            $this->attachments    = app(AttachmentHelperInterface::class);
            $this->billRepository = app(BillRepositoryInterface::class);

            return $next($request);
        });
    }

    /**
     * Edit a recurring transaction.
     *
     * @return Factory|View
     *
     * @throws FinSphereException
     */
    public function edit(Request $request, Recurrence $recurrence): Factory|\Illuminate\Contracts\View\View
    {
        // TODO this should be in the repository.
        $count                              = $recurrence->recurrenceTransactions()->count();
        if (0 === $count) {
            throw new FinSphereException('This recurring transaction has no meta-data. You will have to delete it and recreate it. Sorry!');
        }

        // enrich
        /** @var User $admin */
        $admin                              = auth()->user();
        $enrichment                         = new RecurringEnrichment();
        $enrichment->setUser($admin);

        /** @var Recurrence $recurrence */
        $recurrence                         = $enrichment->enrichSingle($recurrence);

        /** @var RecurrenceTransformer $transformer */
        $transformer                        = app(RecurrenceTransformer::class);
        $array                              = $transformer->transform($recurrence);
        $budgets                            = ExpandedForm::makeSelectListWithEmpty($this->budgetRepos->getActiveBudgets());
        $bills                              = ExpandedForm::makeSelectListWithEmpty($this->billRepository->getActiveBills());

        /** @var RecurrenceRepetition $repetition */
        $repetition                         = $recurrence->recurrenceRepetitions()->first();
        $currentRepType                     = $repetition->repetition_type;
        if ('' !== $repetition->repetition_moment) {
            $currentRepType = sprintf('%s,%s', $currentRepType, $repetition->repetition_moment);
        }

        // put previous url in session if not redirect from store (not "return_to_edit").
        if (true !== session('recurrences.edit.fromUpdate')) {
            $this->rememberPreviousUrl('recurrences.edit.url');
        }
        $request->session()->forget('recurrences.edit.fromUpdate');

        $repetitionEnd                      = 'forever';
        $repetitionEnds                     = [
            'forever'    => (string) trans('finsphere.repeat_forever'),
            'until_date' => (string) trans('finsphere.repeat_until_date'),
            'times'      => (string) trans('finsphere.repeat_times'),
        ];
        if (null !== $recurrence->repeat_until) {
            $repetitionEnd = 'until_date';
        }
        if ($recurrence->repetitions > 0) {
            $repetitionEnd = 'times';
        }

        $weekendResponses                   = [
            RecurrenceRepetitionWeekend::WEEKEND_DO_NOTHING->value    => (string) trans('finsphere.do_nothing'),
            RecurrenceRepetitionWeekend::WEEKEND_SKIP_CREATION->value => (string) trans('finsphere.skip_transaction'),
            RecurrenceRepetitionWeekend::WEEKEND_TO_FRIDAY->value     => (string) trans('finsphere.jump_to_friday'),
            RecurrenceRepetitionWeekend::WEEKEND_TO_MONDAY->value     => (string) trans('finsphere.jump_to_monday'),
        ];

        $hasOldInput                        = null !== $request->old('_token');
        $preFilled                          = [
            'transaction_type'          => strtolower((string) $recurrence->transactionType->type),
            'active'                    => $hasOldInput ? (bool) $request->old('active') : $recurrence->active,
            'apply_rules'               => $hasOldInput ? (bool) $request->old('apply_rules') : $recurrence->apply_rules,
            'deposit_source_id'         => $array['transactions'][0]['source_id'],
            'withdrawal_destination_id' => $array['transactions'][0]['destination_id'],
        ];
        $array['first_date']                = substr((string) $array['first_date'], 0, 10);
        $array['repeat_until']              = substr((string) $array['repeat_until'], 0, 10);
        $tags                               = [];
        foreach ($array['transactions'][0]['tags'] as $tag) {
            $tags[$tag] = $tag;
        }
        $array['transactions'][0]['tags']   = $tags;
        $array['transactions'][0]['amount'] = round((float) $array['transactions'][0]['amount'], $array['transactions'][0]['currency_decimal_places']);
        if (null !== $array['transactions'][0]['foreign_amount'] && '' !== $array['transactions'][0]['foreign_amount']) {
            $array['transactions'][0]['foreign_amount'] = round(
                (float) $array['transactions'][0]['foreign_amount'],
                $array['transactions'][0]['foreign_currency_decimal_places'] ?? 2
            );
        }

        return view('recurring.edit', [
            'recurrence'       => $recurrence,
            'array'            => $array,
            'bills'            => $bills,
            'weekendResponses' => $weekendResponses,
            'budgets'          => $budgets,
            'preFilled'        => $preFilled,
            'currentRepType'   => $currentRepType,
            'repetitionEnd'    => $repetitionEnd,
            'repetitionEnds'   => $repetitionEnds,
        ]);
    }

    /**
     * Update the recurring transaction.
     *
     * @return RedirectResponse
     *
     * @throws FinSphereException
     */
    public function update(RecurrenceFormRequest $request, Recurrence $recurrence)
    {
        $data       = $request->getAll();
        $recurrence = $this->repository->update($recurrence, $data);
        $request->session()->flash('success', (string) trans('finsphere.updated_recurrence', ['title' => $recurrence->title]));
        Log::channel('audit')->info(sprintf('Updated recurrence #%d.', $recurrence->id), $data);

        // store new attachment(s):
        /** @var null|array $files */
        $files      = $request->hasFile('attachments') ? $request->file('attachments') : null;
        if (null !== $files && !auth()->user()->hasRole('demo')) {
            $this->attachments->saveAttachmentsForModel($recurrence, $files);
        }
        if (null !== $files && auth()->user()->hasRole('demo')) {
            Log::channel('audit')->warning(sprintf('The demo user is trying to upload attachments in %s.', __METHOD__));
            session()->flash('info', (string) trans('finsphere.no_att_demo_user'));
        }

        if (count($this->attachments->getMessages()->get('attachments')) > 0) {
            $request->session()->flash('info', $this->attachments->getMessages()->get('attachments'));
        }
        Preferences::mark();
        $redirect   = redirect($this->getPreviousUrl('recurrences.edit.url'));
        if (1 === (int) $request->input('return_to_edit')) {
            // set value so edit routine will not overwrite URL:
            $request->session()->put('recurrences.edit.fromUpdate', true);

            $redirect = redirect(route('recurring.edit', [$recurrence->id]))->withInput(['return_to_edit' => 1]);
        }

        // redirect to previous URL.
        return $redirect;
    }
}
