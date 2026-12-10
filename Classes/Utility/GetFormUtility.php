<?php

/*
 * This file is part of the TYPO3 CMS project.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 *
 * The TYPO3 project - inspiring people to share!
 */

namespace Causal\IgLdapSsoAuth\Utility;

/**
 * Helper for forms submitted with GET in the backend module.
 *
 * Browsers drop the query string of the action of a GET form: the parameters of the URL of a
 * backend module (token, route and arguments) have to be given as hidden fields.
 */
final class GetFormUtility
{
    /**
     * Splits the URL of an action of the module into the action of a GET form, the hidden
     * fields to be added to the form and the name of the field to give to an additional
     * argument of the action (within the same argument namespace).
     *
     * @param string $url URL of an action having at least the argument "configuration"
     * @param string $argument Name of the additional argument
     * @return array{action: string, hiddenFields: array<string, string>, fieldName: string}
     */
    public static function splitUrl(string $url, string $argument): array
    {
        [$action, $query] = array_pad(explode('?', $url, 2), 2, '');

        $hiddenFields = [];
        $fieldName = $argument;
        foreach (explode('&', str_replace('&amp;', '&', $query)) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $name = urldecode($name);
            $hiddenFields[$name] = urldecode($value);
            if (str_ends_with($name, '[configuration]')) {
                $fieldName = substr($name, 0, -strlen('configuration]')) . $argument . ']';
            }
        }

        return [
            'action' => $action,
            'hiddenFields' => $hiddenFields,
            'fieldName' => $fieldName,
        ];
    }
}
