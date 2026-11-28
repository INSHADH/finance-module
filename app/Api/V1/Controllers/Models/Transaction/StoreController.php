<?php

/*
 * StoreController.php
 * Copyright (c) 2021 james@firefly-iii.org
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

namespace FinSphere\Api\V1\Controllers\Models\Transaction;

use FinSphere\Api\V1\Controllers\Controller;
use FinSphere\Api\V1\Requests\Models\Transaction\StoreRequest;
use FinSphere\Enums\UserRoleEnum;
use FinSphere\Exceptions\DuplicateTransactionException;
use FinSphere\Exceptions\FinSphereException;
use FinSphere\Helpers\Collector\GroupCollectorInterface;
use FinSphere\Repositories\TransactionGroup\TransactionGroupRepositoryInterface;
use FinSphere\Rules\IsDuplicateTransaction;
use FinSphere\Support\Http\Api\TransactionFilter;
use FinSphere\Support\JsonApi\Enrichments\TransactionGroupEnrichment;
use FinSphere\Transformers\TransactionGroupTransformer;
use FinSphere\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use League\Fractal\Resource\Item;
use Override;
use Symfony\Component\HttpKernel\Exception\GoneHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Class StoreController
 */
final class StoreController extends Controller
{
    use TransactionFilter;

    #[Override]
    protected array $acceptedRoles = [UserRoleEnum::MANAGE_TRANSACTIONS];
    private TransactionGroupRepositoryInterface $groupRepository;

    /**
     * TransactionController constructor.
     */
    public function __construct()
    {
        parent::__construct();
        $this->middleware(function (Request $request, $next) {
            /** @var User $admin */
            $admin                 = auth()->user();
            $userGroup             = $this->validateUserGroup($request);

            $this->groupRepository = app(TransactionGroupRepositoryInterface::class);
            $this->groupRepository->setUser($admin);
            $this->groupRepository->setUserGroup($userGroup);

            return $next($request);
        });
    }

    /**
     *
     * Store a new transaction.
     *
     * @throws FinSphereException|GoneHttpException|ValidationException
     */
    public function store(StoreRequest $request): JsonResponse
    {
        Log::debug('Now in API StoreController::store()');
        $data               = $request->getAll();
        $data['user']       = auth()->user();
        $data['user_group'] = $this->userGroup;

        try {
            $transactionGroup = $this->groupRepository->store($data);
        } catch (DuplicateTransactionException $e) {
            Log::warning('Caught a duplicate transaction. Return error message.');
            $validator = Validator::make(['transactions' => [['description' => $e->getMessage()]]], [
                'transactions.0.description' => new IsDuplicateTransaction(),
            ]);

            throw new ValidationException($validator);
        } catch (FinSphereException $e) {
            Log::warning('Caught an exception. Return error message.');
            Log::error($e->getMessage());
            $message   = sprintf('Internal exception: %s', $e->getMessage());
            $validator = Validator::make(['transactions' => [['description' => $message]]], ['transactions.0.description' => new IsDuplicateTransaction()]);

            throw new ValidationException($validator);
        }

        $manager            = $this->getManager();

        /** @var User $admin */
        $admin              = auth()->user();

        // use new group collector:
        /** @var GroupCollectorInterface $collector */
        $collector          = app(GroupCollectorInterface::class);
        $collector
            ->setUser($admin)
            ->setUserGroup($this->userGroup)
            // filter on transaction group.
            ->setTransactionGroup($transactionGroup)
            // all info needed for the API:
            ->withAPIInformation()
        ;

        $selectedGroup      = $collector->getGroups()->first();
        if (null === $selectedGroup) {
            throw HttpException::fromStatusCode(410, '200032: Cannot find transaction. Possibly, a rule deleted this transaction after its creation.');
        }

        // enrich
        $enrichment         = new TransactionGroupEnrichment();
        $enrichment->setUser($admin);
        $selectedGroup      = $enrichment->enrichSingle($selectedGroup);

        /** @var TransactionGroupTransformer $transformer */
        $transformer        = app(TransactionGroupTransformer::class);
        $transformer->setParameters($this->parameters);
        $resource           = new Item($selectedGroup, $transformer, 'transactions');

        return response()->json($manager->createData($resource)->toArray())->header('Content-Type', self::CONTENT_TYPE);
    }
}
