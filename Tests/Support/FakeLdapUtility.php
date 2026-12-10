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

namespace Causal\IgLdapSsoAuth\Tests\Support;

use Causal\IgLdapSsoAuth\Utility\LdapUtility;

/**
 * In-memory replacement for \Causal\IgLdapSsoAuth\Utility\LdapUtility, the only class
 * talking to the PHP "ldap" extension.
 *
 * It behaves like a small LDAP directory:
 *
 * - searches are subtree searches below the base DN
 * - filters support "&", "|", "!", presence ("attr=*"), wildcards and "\hh" escapes
 * - attribute names are case-insensitive, results have the shape of ldap_get_entries()
 * - the RDN of each entry is available as attribute (e.g., "uid=newton" => uid: newton)
 * - binding requires the "userPassword" of the entry (an empty DN binds anonymously)
 * - "userPassword" is never returned as attribute
 */
class FakeLdapUtility extends LdapUtility
{
    /** @var list<array{dn: string, attributes: array<string, list<string>>, password: string|null}> */
    private array $entries = [];

    /** @var list<array<string, mixed>> Entries found by the last search, in ldap_get_entries() format */
    private array $result = [];

    private bool $connected = false;

    private ?\Throwable $searchFailure = null;

    /** @var list<array{string|null, string|null, array<int, string>}> Base DN, filter and attributes of every search */
    private array $searches = [];

    /**
     * @param array<int, array<string, mixed>> $entries See addEntry()
     */
    public function __construct(array $entries = [], private bool $reachable = true)
    {
        foreach ($entries as $entry) {
            $this->addEntry($entry);
        }
    }

    /**
     * Adds an entry (or replaces the entry with the same DN). Scalar attribute values
     * are converted to lists.
     *
     * Example:
     *   ['dn' => 'uid=newton,dc=example,dc=com', 'mail' => 'newton@example.com',
     *    'objectClass' => ['inetOrgPerson', 'top'], 'userPassword' => 'secret']
     *
     * @param array<string, mixed> $entry
     */
    public function addEntry(array $entry): self
    {
        $dn = (string)($entry['dn'] ?? throw new \InvalidArgumentException('An entry needs a "dn"', 1767852001));
        $password = null;
        $attributes = [];
        foreach ($entry as $name => $values) {
            if ($name === 'dn') {
                continue;
            }
            if (strtolower($name) === 'userpassword') {
                $password = (string)(is_array($values) ? reset($values) : $values);
                continue;
            }
            $attributes[strtolower($name)] = array_map(strval(...), array_values((array)$values));
        }
        // The RDN is also an attribute of the entry
        [$rdnName, $rdnValue] = explode('=', explode(',', $dn, 2)[0], 2) + [1 => ''];
        $rdnName = strtolower(trim($rdnName));
        if (!isset($attributes[$rdnName]) && $rdnName !== '') {
            $attributes[$rdnName] = [trim($rdnValue)];
        }

        // An entry with the same DN is replaced
        $this->entries = array_values(array_filter($this->entries, static fn(array $existing): bool => strcasecmp($existing['dn'], $dn) !== 0));
        $this->entries[] = ['dn' => $dn, 'attributes' => $attributes, 'password' => $password];

        return $this;
    }

    /**
     * Simulates a server that cannot be contacted (or is back online).
     */
    public function setReachable(bool $reachable): self
    {
        $this->reachable = $reachable;

        return $this;
    }

    /**
     * Makes every search throw the given exception (or work again with null).
     */
    public function failOnSearch(?\Throwable $failure): self
    {
        $this->searchFailure = $failure;

        return $this;
    }

    /**
     * @return list<array{string|null, string|null, array<int, string>}>
     */
    public function getSearches(): array
    {
        return $this->searches;
    }

    public function connect(
        ?string $host = null,
        ?int $port = null,
        ?int $protocol = null,
        ?string $characterSet = null,
        string $serverType = 'OpenLDAP',
        bool $tls = false,
        bool $ssl = false,
        bool $tlsReqcert = false,
        int $timeout = 0
    ): bool {
        $this->connected = $this->reachable;
        $this->status['connect']['status'] = $this->reachable ? 'Success' : "Can't contact LDAP server";

        return $this->reachable;
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function disconnect(): void
    {
        $this->connected = false;
    }

    public function bind(?string $dn = null, #[\SensitiveParameter] ?string $password = null): bool
    {
        $this->status['bind'] = ['dn' => $dn, 'password' => null, 'diagnostic' => '', 'status' => 'Success'];

        if (!$this->reachable) {
            $this->status['bind']['status'] = "Can't contact LDAP server";
            return false;
        }
        if ($dn === null || $dn === '') {
            return true; // Anonymous bind
        }
        foreach ($this->entries as $entry) {
            if (strcasecmp($entry['dn'], $dn) === 0 && $entry['password'] !== null && $entry['password'] === $password) {
                return true;
            }
        }

        $this->status['bind']['status'] = 'Invalid credentials';
        $this->status['bind']['diagnostic'] = 'Invalid credentials';

        return false;
    }

    public function search(
        ?string $baseDn = null,
        ?string $filter = null,
        array $attributes = [],
        bool $attributesOnly = false,
        int $sizeLimit = 0,
        int $timeLimit = 0,
        int $dereferenceAliases = LDAP_DEREF_NEVER,
        bool $continueLastSearch = false
    ): bool {
        if ($this->searchFailure !== null) {
            throw $this->searchFailure;
        }
        $this->searches[] = [$baseDn, $filter, $attributes];
        $this->result = [];

        if (!$baseDn || !$filter) {
            return false;
        }
        $matches = array_filter($this->entries, fn(array $entry): bool => $this->isBelow($entry['dn'], $baseDn));
        if ($matches === [] && !$this->baseDnExists($baseDn)) {
            return false; // "No such object"
        }

        $matcher = $this->compileFilter($filter);
        foreach ($matches as $entry) {
            if ($matcher($entry['attributes'])) {
                $this->result[] = $this->format($entry, $attributes);
            }
        }
        if ($sizeLimit > 0) {
            $this->result = array_slice($this->result, 0, $sizeLimit);
        }

        return true;
    }

    public function getEntries(): array
    {
        return ['count' => count($this->result)] + $this->result;
    }

    public function getFirstEntry()
    {
        if ($this->result === []) {
            return [];
        }
        $first = $this->result[0];
        unset($first['dn']);

        return $first;
    }

    public function getDn(): string
    {
        return $this->result[0]['dn'] ?? '';
    }

    public function hasMoreEntries(): bool
    {
        return false;
    }

    public function getStatus(): array
    {
        return $this->status + ['bind' => ['diagnostic' => '', 'status' => '']];
    }

    private function isBelow(string $dn, string $baseDn): bool
    {
        $dn = strtolower(preg_replace('/\s*,\s*/', ',', $dn));
        $baseDn = strtolower(preg_replace('/\s*,\s*/', ',', $baseDn));

        return $dn === $baseDn || str_ends_with($dn, ',' . $baseDn);
    }

    private function baseDnExists(string $baseDn): bool
    {
        // A base DN is valid when it is the suffix of some entry, e.g., "dc=example,dc=com"
        foreach ($this->entries as $entry) {
            if ($this->isBelow($entry['dn'], $baseDn)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{dn: string, attributes: array<string, list<string>>, password: string|null} $entry
     * @param array<int, string> $requestedAttributes
     * @return array<string, mixed> Entry in ldap_get_entries() format
     */
    private function format(array $entry, array $requestedAttributes): array
    {
        $requested = array_map(strtolower(...), $requestedAttributes);
        $formatted = [];
        $index = 0;
        foreach ($entry['attributes'] as $name => $values) {
            if ($requested !== [] && !in_array($name, $requested, true)) {
                continue;
            }
            $formatted[$name] = ['count' => count($values)] + $values;
            $formatted[$index++] = $name;
        }

        return ['count' => $index] + $formatted + ['dn' => $entry['dn']];
    }

    /**
     * @return \Closure(array<string, list<string>>): bool
     */
    private function compileFilter(string $filter): \Closure
    {
        $position = 0;
        $matcher = $this->parseFilter(trim($filter), $position);
        if ($position !== strlen(trim($filter))) {
            throw new \InvalidArgumentException('Unsupported LDAP filter: ' . $filter, 1767852002);
        }

        return $matcher;
    }

    /**
     * @return \Closure(array<string, list<string>>): bool
     */
    private function parseFilter(string $filter, int &$position): \Closure
    {
        if (($filter[$position] ?? '') !== '(') {
            throw new \InvalidArgumentException('Unsupported LDAP filter: ' . $filter, 1767852003);
        }
        $position++;
        $operator = $filter[$position] ?? '';

        if ($operator === '&' || $operator === '|' || $operator === '!') {
            $position++;
            $operands = [];
            while (($filter[$position] ?? '') === '(') {
                $operands[] = $this->parseFilter($filter, $position);
            }
            $this->expect($filter, $position, ')');

            return match ($operator) {
                '&' => static fn(array $attributes): bool => array_reduce($operands, static fn(bool $carry, \Closure $operand): bool => $carry && $operand($attributes), true),
                '|' => static fn(array $attributes): bool => array_reduce($operands, static fn(bool $carry, \Closure $operand): bool => $carry || $operand($attributes), false),
                default => static fn(array $attributes): bool => !($operands[0] ?? static fn(): bool => false)($attributes),
            };
        }

        // The item ends at the first ")" that is not escaped
        $end = $position;
        while (($filter[$end] ?? '') !== ')' || ($end > $position && $filter[$end - 1] === '\\')) {
            if ($end >= strlen($filter)) {
                throw new \InvalidArgumentException('Unsupported LDAP filter: ' . $filter, 1767852006);
            }
            $end++;
        }
        if (!str_contains(substr($filter, $position, $end - $position), '=')) {
            throw new \InvalidArgumentException('Unsupported LDAP filter: ' . $filter, 1767852004);
        }
        [$name, $rawValue] = explode('=', substr($filter, $position, $end - $position), 2);
        $position = $end + 1;
        $name = strtolower(trim($name));

        if ($rawValue === '*') {
            return static fn(array $attributes): bool => !empty($attributes[$name]);
        }
        $pattern = '/^' . implode('.*', array_map(
            fn(string $part): string => preg_quote($this->unescape($part), '/'),
            explode('*', $rawValue)
        )) . '$/iu';

        return static function (array $attributes) use ($name, $pattern): bool {
            foreach ($attributes[$name] ?? [] as $value) {
                if (preg_match($pattern, $value)) {
                    return true;
                }
            }

            return false;
        };
    }

    private function expect(string $filter, int &$position, string $character): void
    {
        if (($filter[$position] ?? '') !== $character) {
            throw new \InvalidArgumentException('Unsupported LDAP filter: ' . $filter, 1767852005);
        }
        $position++;
    }

    private function unescape(string $value): string
    {
        // "\hh" is a hexadecimal escape, "\c" simply stands for the character c
        return preg_replace_callback(
            '/\\\\([0-9a-fA-F]{2}|.)/',
            static fn(array $match): string => strlen($match[1]) === 2 && ctype_xdigit($match[1]) ? chr((int)hexdec($match[1])) : $match[1],
            $value
        );
    }
}
