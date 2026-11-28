<?php

/*
 * DestroyController.php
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

namespace FinSphere\Api\V1\Controllers\Models\TransactionLinkType;

use FinSphere\Api\V1\Controllers\Controller;
use FinSphere\Exceptions\FinSphereException;
use FinSphere\Models\LinkType;
use FinSphere\Repositories\LinkType\LinkTypeRepositoryInterface;
use FinSphere\Support\Facades\Preferences;
use FinSphere\Support\Http\Api\TransactionFilter;
use FinSphere\User;
use Illuminate\Http\JsonResponse;

/**
 * Class DestroyController
 */
final class DestroyController extends Controller
{
    use TransactionFilter;

    private LinkTypeRepositoryInterface $repository;

    /**
     * LinkTypeController constructor.
     */
    public function __construct()
    {
        parent::__construct();
        $this->middleware(function ($request, $next) {
            /** @var User $user */
            $user             = auth()->user();
            $this->repository = app(LinkTypeRepositoryInterface::class);
            $this->repository->setUser($user);

            return $next($request);
        });
    }

    /**
     *
     * Delete the resource.
     *
     * @throws FinSphereException
     */
    public function destroy(LinkType $linkType): JsonResponse
    {
        if (false === $linkType->editable) {
            throw new FinSphereException('200020: Link type cannot be changed.');
        }

        $this->repository->destroy($linkType);
        Preferences::mark();

        return response()->json([], 204);
    }
}
