<?php

/**
 * CreateController.php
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
use FinSphere\Repositories\Account\AccountRepositoryInterface;
use FinSphere\Repositories\TransactionGroup\TransactionGroupRepositoryInterface;
use FinSphere\Services\Internal\Update\GroupCloneService;
use FinSphere\Support\Facades\Preferences;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Safe\Exceptions\UrlException;

use function Safe\parse_url;

/**
 * Class CreateController
 */
final class CreateController extends Controller
{
    private TransactionGroupRepositoryInterface $repository;

    /**
     * CreateController constructor.
     */
    public function __construct()
    {
        parent::__construct();

        $this->middleware(function ($request, $next) {
            app('view')->share('title', (string) trans('finsphere.transactions'));
            app('view')->share('mainTitleIcon', 'bi-shuffle');
            $this->repository = app(TransactionGroupRepositoryInterface::class);

            return $next($request);
        });
    }

    public function cloneGroup(Request $request): JsonResponse
    {
        $groupId = (int) $request->input('id');
        if (0 !== $groupId) {
            $group = $this->repository->find($groupId);
            if ($group instanceof TransactionGroup) {
                /** @var GroupCloneService $service */
                $service  = app(GroupCloneService::class);
                $newGroup = $service->cloneGroup($group);

                Preferences::mark();

                $title    = '' === (string) $newGroup->title ? $newGroup->transactionJournals()->first()->description : $newGroup->title;
                $link     = route('transactions.show', [$newGroup->id]);
                session()->flash('success', trans('finsphere.stored_journal', ['description' => $title]));
                session()->flash('success_url', $link);

                if ('edit' === $request->input('redirect')) {
                    return response()->json(['redirect' => route('transactions.edit', [$newGroup->id]).'?_from='.urlencode($this->requestFrom)]);
                }

                return response()->json(['redirect' => route('index').$this->requestFrom]);
            }
        }

        return response()->json(['redirect' => route('index').$this->requestFrom]);
    }

    /**
     * Create a new transaction group.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws UrlException
     */
    public function create(?string $objectType): Factory|View
    {
        Preferences::mark();

        $sourceId             = (int) request()->get('source');
        $destinationId        = (int) request()->get('destination');

        /** @var AccountRepositoryInterface $accountRepository */
        $accountRepository    = app(AccountRepositoryInterface::class);
        $cash                 = $accountRepository->getCashAccount();
        $preFilled            = session()->has('preFilled') ? session('preFilled') : [];
        $subTitle             = (string) trans(sprintf('breadcrumbs.create_%s', strtolower((string) $objectType)));
        $subTitleIcon         = 'bi-plus';

        $allowedOpposingTypes = config('finsphere.allowed_opposing_types');
        $accountToTypes       = config('finsphere.account_to_transaction');
        $previousUrl          = $this->rememberPreviousUrl('transactions.create.url');
        $parts                = parse_url((string) $previousUrl);
        $search               = sprintf('?%s', $parts['query'] ?? '');
        $previousUrl          = str_replace($search, '', $previousUrl);

        // map info:
        $longitude            = config('finsphere.default_location.longitude');
        $latitude             = config('finsphere.default_location.latitude');
        $zoomLevel            = config('finsphere.default_location.zoom_level');

        session()->put('preFilled', $preFilled);

        return view('transactions.create', [
            'subTitleIcon'         => $subTitleIcon,
            'cash'                 => $cash,
            //            'longitude'            => $longitude,
            //            'latitude'             => $latitude,
            //            'zoomLevel'            => $zoomLevel,
            'objectType'           => $objectType,
            'subTitle'             => $subTitle,
            'previousUrl'          => $previousUrl,
            'preFilled'            => $preFilled,
            'allowedOpposingTypes' => $allowedOpposingTypes,
            'accountToTypes'       => $accountToTypes,
            'sourceId'             => $sourceId,
            'destinationId'        => $destinationId,
        ]);
    }
}
