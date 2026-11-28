<?php

/*
 * CategoryObserver.php
 * Copyright (c) 2023 james@firefly-iii.org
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

namespace FinSphere\Handlers\Observer;

use FinSphere\Models\Attachment;
use FinSphere\Models\Category;
use FinSphere\Repositories\Attachment\AttachmentRepositoryInterface;
use Illuminate\Support\Facades\Log;

/**
 * Class CategoryObserver
 */
class DeletedCategoryObserver
{
    public function deleting(Category $category): void
    {
        Log::debug('Observe "deleting" of a category.');

        $repository = app(AttachmentRepositoryInterface::class);
        $repository->setUser($category->user);

        /** @var Attachment $attachment */
        foreach ($category->attachments()->get() as $attachment) {
            $repository->destroy($attachment);
        }
        $category->notes()->delete();
    }
}
