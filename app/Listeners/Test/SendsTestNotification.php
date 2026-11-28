<?php

/*
 * SendsTestNotification.php
 * Copyright (c) 2026 james@firefly-iii.org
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

namespace FinSphere\Listeners\Test;

use FinSphere\Events\Test\OwnerTestsNotificationChannel;
use FinSphere\Events\Test\UserTestsNotificationChannel;
use FinSphere\Notifications\NotificationSender;
use FinSphere\Notifications\Test\OwnerTestNotificationEmail;
use FinSphere\Notifications\Test\OwnerTestNotificationPushover;
use FinSphere\Notifications\Test\OwnerTestNotificationSlack;
use FinSphere\Notifications\Test\UserTestNotificationEmail;
use FinSphere\Notifications\Test\UserTestNotificationPushover;
use FinSphere\Notifications\Test\UserTestNotificationSlack;
use Illuminate\Support\Facades\Log;

class SendsTestNotification
{
    public function handle(OwnerTestsNotificationChannel|UserTestsNotificationChannel $event): void
    {
        Log::debug(sprintf('Now in SendsTestNotification::handle(%s->"%s")', get_class($event), $event->channel));

        $type = str_contains(get_class($event), 'Owner') ? 'owner' : 'user';
        $key  = sprintf('%s-%s', $type, $event->channel);

        switch ($key) {
            case 'user-email':
                $class = UserTestNotificationEmail::class;

                break;

            case 'user-slack':
                $class = UserTestNotificationSlack::class;

                break;

            case 'user-pushover':
                $class = UserTestNotificationPushover::class;

                break;

            case 'owner-email':
                $class = OwnerTestNotificationEmail::class;

                break;

            case 'owner-slack':
                $class = OwnerTestNotificationSlack::class;

                break;

            case 'owner-pushover':
                $class = OwnerTestNotificationPushover::class;

                break;

            default:
                Log::error(sprintf('Unknown key "%s" in sendTestNotification method.', $key));

                return;
        }
        Log::debug(sprintf('Will send %s as a notification.', $class));
        NotificationSender::send($event->{$type}, new $class());
        Log::debug(sprintf('If you see no errors above this line, test notification was sent over channel "%s"', $event->channel));
    }
}
