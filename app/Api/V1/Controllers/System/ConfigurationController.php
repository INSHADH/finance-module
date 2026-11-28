<?php

/*
 * ConfigurationController.php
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

namespace FinSphere\Api\V1\Controllers\System;

use FinSphere\Api\V1\Controllers\Controller;
use FinSphere\Api\V1\Requests\System\UpdateRequest;
use FinSphere\Enums\WebhookDelivery;
use FinSphere\Enums\WebhookResponse;
use FinSphere\Enums\WebhookTrigger;
use FinSphere\Exceptions\FinSphereException;
use FinSphere\Support\Binder\EitherConfigKey;
use FinSphere\Support\Facades\AppConfiguration;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Class ConfigurationController
 */
final class ConfigurationController extends Controller
{
    /**
     * @throws FinSphereException
     */
    public function index(): JsonResponse
    {
        try {
            $dynamicData = $this->getDynamicConfiguration();
        } catch (FinSphereException $e) {
            Log::error($e->getMessage());
            Log::error($e->getTraceAsString());

            throw new FinSphereException('200030: Could not load config variables.', 0, $e);
        }
        $staticData = $this->getStaticConfiguration();
        $return     = [];
        foreach ($dynamicData as $key => $value) {
            $return[] = [
                'title'    => sprintf('configuration.%s', $key),
                'value'    => $value,
                'editable' => true,
            ];
        }
        foreach ($staticData as $key => $value) {
            $return[] = [
                'title'    => $key,
                'value'    => $value,
                'editable' => false,
            ];
        }

        return response()->api($return);
    }

    /**
     */
    public function show(string $configKey): JsonResponse
    {
        $dynamic  = $this->getDynamicConfiguration();
        $shortKey = str_replace('configuration.', '', $configKey);
        if (str_starts_with($configKey, 'configuration.')) {
            $data = [
                'title'    => $configKey,
                'value'    => $dynamic[$shortKey],
                'editable' => true,
            ];

            return response()->api(['data' => $data])->header('Content-Type', self::JSON_CONTENT_TYPE);
        }
        if (str_starts_with($configKey, 'webhook.')) {
            $data = [
                'title'    => $configKey,
                'value'    => $this->getWebhookConfiguration($configKey),
                'editable' => false,
            ];

            return response()->api(['data' => $data])->header('Content-Type', self::JSON_CONTENT_TYPE);
        }

        // fallback
        $data     = [
            'title'    => $configKey,
            'value'    => config($shortKey),
            'editable' => false,
        ];

        return response()->api(['data' => $data])->header('Content-Type', self::JSON_CONTENT_TYPE);
    }

    /**
     *
     * Update the configuration.
     *
     * @throws FinSphereException
     * @throws ValidationException
     */
    public function update(UpdateRequest $request, string $name): JsonResponse
    {
        $data      = $request->getAll();
        $shortName = str_replace('configuration.', '', $name);

        AppConfiguration::set($shortName, $data['value']);

        // get updated config:
        $newConfig = $this->getDynamicConfiguration();
        $data      = [
            'title'    => $name,
            'value'    => $newConfig[$shortName],
            'editable' => true,
        ];

        return response()->api(['data' => $data])->header('Content-Type', self::CONTENT_TYPE);
    }

    /**
     * Get all config values.
     *
     * @throws FinSphereException
     */
    private function getDynamicConfiguration(): array
    {
        $isDemoSite            = AppConfiguration::get('is_demo_site', false);
        $updateCheck           = AppConfiguration::get('permission_update_check', -1);
        $singleUser            = AppConfiguration::get('single_user_mode', true);
        $lastCheck             = AppConfiguration::get('last_update_check', 1);
        $enableExchangeRates   = AppConfiguration::get('enable_exchange_rates', config('cer.enabled'));
        $useRunningBalance     = AppConfiguration::get('use_running_balance', true);
        $enableExternalMap     = AppConfiguration::get('enable_external_map', false);
        $enableExternalRates   = AppConfiguration::get('enable_external_rates', false);
        $allowWebhooks         = AppConfiguration::get('allow_webhooks', false);
        $enableBatchProcessing = AppConfiguration::get('enable_batch_processing', true);
        $validUrlProtocols     = AppConfiguration::get('valid_url_protocols', config('finsphere.valid_url_protocols'));

        return [
            'is_demo_site'            => $isDemoSite?->data,
            'permission_update_check' => null === $updateCheck ? null : (int) $updateCheck->data,
            'single_user_mode'        => $singleUser?->data,
            'last_update_check'       => null === $lastCheck ? null : (int) $lastCheck->data,
            'enable_exchange_rates'   => $enableExchangeRates?->data,
            'use_running_balance'     => $useRunningBalance?->data,
            'enable_external_map'     => $enableExternalMap?->data,
            'enable_external_rates'   => $enableExternalRates?->data,
            'allow_webhooks'          => $allowWebhooks?->data,
            'enable_batch_processing' => $enableBatchProcessing?->data,
            'valid_url_protocols'     => $validUrlProtocols->data ?? config('finsphere.valid_url_protocols'),
        ];
    }

    private function getStaticConfiguration(): array
    {
        $list   = EitherConfigKey::$static;
        $return = [];
        foreach ($list as $key) {
            $return[$key] = config($key);
        }

        return $return;
    }

    private function getWebhookConfiguration(string $configKey): array
    {
        switch ($configKey) {
            case 'webhook.triggers':
                $cases = WebhookTrigger::cases();
                $data  = [];
                foreach ($cases as $c) {
                    $data[$c->name] = $c->value;
                }

                return $data;

            case 'webhook.responses':
                $cases = WebhookResponse::cases();
                $data  = [];
                foreach ($cases as $c) {
                    $data[$c->name] = $c->value;
                }

                return $data;

            case 'webhook.deliveries':
                $cases = WebhookDelivery::cases();
                $data  = [];
                foreach ($cases as $c) {
                    $data[$c->name] = $c->value;
                }

                return $data;

            default:
                throw new FinSphereException(sprintf('Unknown webhook configuration key "%s".', $configKey));
        }
    }
}
