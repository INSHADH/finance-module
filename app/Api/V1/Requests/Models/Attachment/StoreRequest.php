<?php

/**
 * AttachmentStoreRequest.php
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

namespace FinSphere\Api\V1\Requests\Models\Attachment;

use FinSphere\Rules\IsValidAttachmentModel;
use FinSphere\Support\Request\ChecksLogin;
use FinSphere\Support\Request\ConvertsDataTypes;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Class StoreRequest
 */
class StoreRequest extends FormRequest
{
    use ChecksLogin;
    use ConvertsDataTypes;

    protected array $acceptedRoles = [];

    /**
     * Get all data from the request.
     */
    public function getAll(): array
    {
        return [
            'filename'        => $this->convertString('filename'),
            'title'           => $this->convertString('title'),
            'notes'           => $this->stringWithNewlines('notes'),
            'attachable_type' => $this->convertString('attachable_type'),
            'attachable_id'   => $this->convertInteger('attachable_id'),
        ];
    }

    /**
     * The rules that the incoming request must be matched against.
     */
    public function rules(): array
    {
        $models = config('finsphere.valid_attachment_models');
        $models = array_map(static fn (string $className): string => str_replace('FinSphere\Models\\', '', $className), $models);
        $models = implode(',', $models);
        $model  = $this->convertString('attachable_type');

        return [
            'filename'        => ['required', 'min:1', 'max:255'],
            'title'           => ['min:1', 'max:255'],
            'notes'           => ['min:1', 'max:32768'],
            'attachable_type' => sprintf('required|in:%s', $models),
            'attachable_id'   => ['required', 'numeric', new IsValidAttachmentModel($model)],
        ];
    }
}
