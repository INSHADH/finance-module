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

namespace FinSphere\Api\V1\Controllers\Webhook;

use FinSphere\Api\V1\Controllers\Controller;
use FinSphere\Exceptions\FinSphereException;
use FinSphere\Models\Webhook;
use FinSphere\Models\WebhookAttempt;
use FinSphere\Models\WebhookMessage;
use FinSphere\Repositories\Webhook\WebhookRepositoryInterface;
use FinSphere\Support\Facades\AppConfiguration;
use FinSphere\Support\Facades\Preferences;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Class DestroyController
 */
final class DestroyController extends Controller
{
    private WebhookRepositoryInterface $repository;

    public function __construct()
    {
        parent::__construct();
        $this->middleware(function ($request, $next) {
            $this->repository = app(WebhookRepositoryInterface::class);
            $this->repository->setUser(auth()->user());

            return $next($request);
        });
    }

    /**
     *
     * Remove the specified resource from storage.
     */
    public function destroy(Webhook $webhook): JsonResponse
    {
        if (false === AppConfiguration::get('allow_webhooks', config('finsphere.allow_webhooks'))->data) {
            Log::channel('audit')->warning(sprintf('User tries to destroy webhook #%d. but webhooks are DISABLED.', $webhook->id));

            throw new NotFoundHttpException('Webhooks are not enabled.');
        }

        Log::channel('audit')->info(sprintf('User destroys webhook #%d.', $webhook->id));
        $this->repository->destroy($webhook);
        Preferences::mark();

        return response()->json([], 204);
    }

    /**
     *
     * Remove the specified resource from storage.
     *
     * @throws FinSphereException
     */
    public function destroyAttempt(Webhook $webhook, WebhookMessage $message, WebhookAttempt $attempt): JsonResponse
    {
        if ($message->webhook_id !== $webhook->id) {
            throw new FinSphereException('200040: Webhook and webhook message are no match');
        }
        if ($attempt->webhook_message_id !== $message->id) {
            throw new FinSphereException('200041: Webhook message and webhook attempt are no match');
        }

        if (false === AppConfiguration::get('allow_webhooks', config('finsphere.allow_webhooks'))->data) {
            Log::channel('audit')->warning(sprintf(
                'User tries to destroy webhook #%d, message #%d, attempt #%d, but webhooks are DISABLED.',
                $webhook->id,
                $message->id,
                $attempt->id
            ));

            throw new NotFoundHttpException('Webhooks are not enabled.');
        }

        Log::channel('audit')->info(sprintf('User destroys webhook #%d, message #%d, attempt #%d.', $webhook->id, $message->id, $attempt->id));

        $this->repository->destroyAttempt($attempt);
        Preferences::mark();

        return response()->json([], 204);
    }

    /**
     *
     * Remove the specified resource from storage.
     *
     * @throws FinSphereException
     */
    public function destroyMessage(Webhook $webhook, WebhookMessage $message): JsonResponse
    {
        if ($message->webhook_id !== $webhook->id) {
            throw new FinSphereException('200040: Webhook and webhook message are no match');
        }

        if (false === AppConfiguration::get('allow_webhooks', config('finsphere.allow_webhooks'))->data) {
            Log::channel('audit')->warning(sprintf('User tries to destroy webhook #%d, message #%d, but webhooks are DISABLED.', $webhook->id, $message->id));

            throw new NotFoundHttpException('Webhooks are not enabled.');
        }
        Log::channel('audit')->info(sprintf('User destroys webhook #%d, message #%d.', $webhook->id, $message->id));

        $this->repository->destroyMessage($message);
        Preferences::mark();

        return response()->json([], 204);
    }
}
