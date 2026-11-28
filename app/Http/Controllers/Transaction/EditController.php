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

namespace FinSphere\Http\Controllers\Transaction;

use FinSphere\Http\Controllers\Controller;
use FinSphere\Models\TransactionGroup;
use FinSphere\Models\TransactionJournal;
use FinSphere\Repositories\Account\AccountRepositoryInterface;
use FinSphere\Repositories\Journal\JournalRepositoryInterface;
use FinSphere\Support\Facades\AppConfiguration;
use FinSphere\Support\Facades\Preferences;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Redirector;
use Illuminate\View\View;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Safe\Exceptions\UrlException;

use function Safe\parse_url;

/**
 * Class EditController
 */
final class EditController extends Controller
{
    private JournalRepositoryInterface $repository;

    /**
     * IndexController constructor.
     */
    public function __construct()
    {
        parent::__construct();

        // translations:
        $this->middleware(function ($request, $next) {
            app('view')->share('title', (string) trans('finsphere.transactions'));
            app('view')->share('mainTitleIcon', 'bi-shuffle');

            $this->repository = app(JournalRepositoryInterface::class);

            return $next($request);
        });
    }

    /**
     * @return Factory|RedirectResponse|View
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws UrlException
     */
    public function edit(TransactionGroup $transactionGroup): Factory|\Illuminate\Contracts\View\View|Redirector|RedirectResponse
    {
        Preferences::mark();

        if (!$this->isEditableGroup($transactionGroup)) {
            return $this->redirectGroupToAccount($transactionGroup);
        }

        /** @var AccountRepositoryInterface $repository */
        $repository           = app(AccountRepositoryInterface::class);
        $allowedOpposingTypes = config('finsphere.allowed_opposing_types');
        $accountToTypes       = config('finsphere.account_to_transaction');
        $expectedSourceTypes  = config('finsphere.expected_source_types');
        $allowedSourceDests   = config('finsphere.source_dests');
        $title                = $transactionGroup->transactionJournals()->count() > 1
            ? $transactionGroup->title
            : $transactionGroup->transactionJournals()->first()->description;
        $subTitle             = (string) trans('finsphere.edit_transaction_title', ['description' => $title]);
        $subTitleIcon         = 'bi-plus';
        $cash                 = $repository->getCashAccount();
        $previousUrl          = $this->rememberPreviousUrl('transactions.edit.url');
        $parts                = parse_url((string) $previousUrl);
        $search               = sprintf('?%s', $parts['query'] ?? '');
        $previousUrl          = str_replace($search, '', $previousUrl);

        // settings necessary for v2
        $optionalFields       = Preferences::get('transaction_journal_optional_fields', [])->data;
        if (!is_array($optionalFields)) {
            $optionalFields = [];
        }
        // not really a fan of this, but meh.
        $optionalDateFields   = [
            'interest_date' => $optionalFields['interest_date'] ?? false,
            'book_date'     => $optionalFields['book_date'] ?? false,
            'process_date'  => $optionalFields['process_date'] ?? false,
            'due_date'      => $optionalFields['due_date'] ?? false,
            'payment_date'  => $optionalFields['payment_date'] ?? false,
            'invoice_date'  => $optionalFields['invoice_date'] ?? false,
        ];
        $optionalFields['external_url'] ??= false;
        $optionalFields['location']     ??= false;
        $optionalFields['location']
                              = true === $optionalFields['location'] && true === AppConfiguration::get('enable_external_map', config('finsphere.enable_external_map'))->data;

        // map info voor v2:
        $longitude            = config('finsphere.default_location.longitude');
        $latitude             = config('finsphere.default_location.latitude');
        $zoomLevel            = config('finsphere.default_location.zoom_level');

        return view('transactions.edit', [
            'cash'                 => $cash,
            'allowedSourceDests'   => $allowedSourceDests,
            'expectedSourceTypes'  => $expectedSourceTypes,
            'optionalDateFields'   => $optionalDateFields,
            'longitude'            => $longitude,
            'latitude'             => $latitude,
            'zoomLevel'            => $zoomLevel,
            'optionalFields'       => $optionalFields,
            'subTitle'             => $subTitle,
            'subTitleIcon'         => $subTitleIcon,
            'transactionGroup'     => $transactionGroup,
            'allowedOpposingTypes' => $allowedOpposingTypes,
            'accountToTypes'       => $accountToTypes,
            'previousUrl'          => $previousUrl,
        ]);
    }

    public function unreconcile(TransactionJournal $journal): JsonResponse
    {
        $this->repository->unreconcileById($journal->id);

        return response()->json([], 204);
    }
}
