<?php

/*
 * GeneratesJsonTranslations.php
 * Part of the Finance Module, a modified version of Firefly III.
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

namespace FireflyIII\Console\Commands\Tools;

use FireflyIII\Console\Commands\ShowsFriendlyMessages;
use Illuminate\Console\Command;

/**
 * Builds public/v3/i18n/<locale>.json from resources/lang/<locale>/*.php.
 *
 * The v3 frontend loads these files with i18next. Upstream generated them with an
 * external release tool, so they are not part of the source tree.
 */
final class GeneratesJsonTranslations extends Command
{
    use ShowsFriendlyMessages;

    protected $description = 'Generate the JSON translation files used by the v3 frontend.';
    protected $signature   = 'firefly-iii:json-translations';

    public function handle(): int
    {
        $langDir   = resource_path('lang');
        $targetDir = public_path('v3/i18n');
        if (!is_dir($targetDir) && !mkdir($targetDir, 0o755, true) && !is_dir($targetDir)) {
            $this->friendlyError(sprintf('Cannot create directory %s', $targetDir));

            return Command::FAILURE;
        }

        $written = 0;
        foreach (glob($langDir.'/*', GLOB_ONLYDIR) ?: [] as $localeDir) {
            $files = glob($localeDir.'/*.php') ?: [];
            if ([] === $files) {
                continue;
            }
            $result = [];
            foreach ($files as $file) {
                $strings = require $file;
                if (!is_array($strings)) {
                    continue;
                }
                $result[basename($file, '.php')] = $this->convert($strings);
            }
            ksort($result);
            $locale = str_replace('_', '-', basename($localeDir));
            $json   = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            file_put_contents(sprintf('%s/%s.json', $targetDir, $locale), $json);
            $this->friendlyPositive(sprintf('Wrote %s.json (%d files).', $locale, count($result)));
            ++$written;
        }
        if (0 === $written) {
            $this->friendlyWarning('No translation folders found.');
        }

        return Command::SUCCESS;
    }

    /**
     * Turn Laravel ":placeholder" markers into i18next "{{placeholder}}" markers, recursively.
     */
    private function convert(array $strings): array
    {
        $out = [];
        foreach ($strings as $key => $value) {
            if (is_array($value)) {
                $out[$key] = $this->convert($value);

                continue;
            }
            $out[$key] = is_string($value) ? (string) preg_replace('/(?<![\w:]):([a-zA-Z_][a-zA-Z0-9_]*)/', '{{$1}}', $value) : $value;
        }

        return $out;
    }
}
