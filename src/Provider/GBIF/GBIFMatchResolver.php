<?php

namespace Somms\BV2Observation\Provider\GBIF;

use GuzzleHttp\Client;

/**
 * Resolves names via GBIF GET /v1/species/match and optional accepted-usage follow-up.
 */
class GBIFMatchResolver
{
    public const USER_AGENT = 'TaxaImporter-GBIF/1.0';
    public const MATCH_URL = 'https://api.gbif.org/v1/species/match';
    public const SPECIES_URL = 'https://api.gbif.org/v1/species/';

    private const SPECIES_RANKS = ['SPECIES', 'SUBSPECIES', 'VARIETY', 'FORM'];
    private const BELOW_OR_GENUS = ['GENUS', 'SUBGENUS', 'SPECIES', 'SUBSPECIES', 'VARIETY', 'FORM'];

    /** @var callable(string):array */
    private $httpGet;

    public function __construct(?callable $httpGet = null)
    {
        $this->httpGet = $httpGet ?? [$this, 'defaultHttpGet'];
    }

    /**
     * @param array{
     *   strict?: bool,
     *   reject_genus_keys?: bool,
     *   binomen_retry?: bool,
     *   accepted_ranks?: list<string>
     * } $matchOptions
     *
     * @return array{
     *   ok: bool,
     *   parser: array<string, mixed>,
     *   gbif_match_type: string,
     *   gbif_rank: string,
     *   gbif_resolution: string,
     *   gbif_match_note: string
     * }
     */
    public function resolve(string $name, array $matchOptions = []): array
    {
        $strict = (bool) ($matchOptions['strict'] ?? false);
        $rejectGenusKeys = (bool) ($matchOptions['reject_genus_keys'] ?? false);
        $binomenRetry = (bool) ($matchOptions['binomen_retry'] ?? true);
        $acceptedRanks = $this->normalizeRanks($matchOptions['accepted_ranks'] ?? []);

        try {
            $raw = $this->speciesMatch($name, $strict);
        } catch (\Throwable $e) {
            return $this->outcome(false, [], '', '', 'error', $e->getMessage());
        }

        $matchType = strtoupper((string) ($raw['matchType'] ?? ''));

        try {
            $concept = $this->followAccepted($raw);
        } catch (\Throwable $e) {
            return $this->outcome(
                false,
                [],
                $matchType,
                strtoupper((string) ($raw['rank'] ?? '')),
                'error',
                'accepted_follow_error:' . $e->getMessage()
            );
        }

        $rank = strtoupper((string) ($concept['rank'] ?? ''));
        $fromSpeciesLikeQuery = $this->looksLikeSpeciesName($name);
        $key = (string) ($concept['key'] ?? $concept['usageKey'] ?? '');

        if ($matchType === 'NONE' || $key === '') {
            return $this->outcome(
                false,
                [],
                $matchType,
                $rank,
                'none',
                'no_usageKey'
            );
        }

        if ($rejectGenusKeys && $fromSpeciesLikeQuery && $rank === 'GENUS') {
            $usage = (string) ($concept['key'] ?? $raw['usageKey'] ?? '');
            $rejected = sprintf(
                'rejected_genus:%s:%s:%s',
                $usage,
                (string) ($concept['scientificName'] ?? $raw['scientificName'] ?? ''),
                $matchType
            );
            $failResolution = $matchType === 'HIGHERRANK'
                ? 'unresolved_higherrank_genus'
                : 'unresolved_genus_rank';

            if ($binomenRetry) {
                return $this->binomenRetry(
                    $name,
                    $strict,
                    $acceptedRanks,
                    $raw,
                    $matchType,
                    $rejected,
                    $failResolution
                );
            }

            return $this->outcome(false, [], $matchType, $rank, $failResolution, $rejected);
        }

        if (!$this->rankAllowed($rank, $acceptedRanks)) {
            return $this->outcome(
                false,
                [],
                $matchType,
                $rank,
                'none',
                'rank_not_accepted:' . $rank
            );
        }

        $parser = $this->toParserPayload($concept);
        if ($parser['key'] === '') {
            return $this->outcome(
                false,
                [],
                $matchType,
                $rank,
                'none',
                'no_usageKey'
            );
        }

        $note = !empty($concept['synonym'])
            ? 'accepted_via_synonym'
            : '';

        return $this->outcome(true, $parser, $matchType, $rank, 'backbone_match', $note);
    }

    /**
     * First two tokens after stripping parentheses (Python gbif_match parity).
     */
    public static function binomenFromName(string $name): string
    {
        $tokens = self::nameTokens($name);
        if (count($tokens) < 2) {
            return '';
        }

        return $tokens[0] . ' ' . rtrim($tokens[1], ',');
    }

    /**
     * @return list<string>
     */
    public static function nameTokens(string $name): array
    {
        $normalized = trim(preg_replace('/\s+/', ' ', str_replace(['(', ')'], ' ', $name)) ?? '');
        $parts = preg_split('/\s+/', $normalized) ?: [];

        return array_values(array_filter($parts, static fn ($t) => $t !== ''));
    }

    /**
     * @return array<string, mixed>
     */
    private function speciesMatch(string $name, bool $strict): array
    {
        $query = http_build_query([
            'name' => $name,
            'strict' => $strict ? 'true' : 'false',
        ]);
        $data = ($this->httpGet)(self::MATCH_URL . '?' . $query);
        if (!is_array($data)) {
            throw new \RuntimeException('GBIF match returned non-object JSON');
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function followAccepted(array $data): array
    {
        if (!$this->isSynonym($data)) {
            if (!isset($data['key'])) {
                $data['key'] = $data['usageKey'] ?? '';
            }

            return $data;
        }

        $acceptedKey = $data['acceptedUsageKey'] ?? $data['acceptedKey'] ?? null;
        if ($acceptedKey === null || $acceptedKey === '') {
            $rank = strtoupper((string) ($data['rank'] ?? ''));
            if (in_array($rank, self::SPECIES_RANKS, true)) {
                $acceptedKey = $data['speciesKey'] ?? null;
            }
        }

        if ($acceptedKey === null || $acceptedKey === '') {
            if (!isset($data['key'])) {
                $data['key'] = $data['usageKey'] ?? '';
            }

            return $data;
        }

        $detail = ($this->httpGet)(self::SPECIES_URL . $acceptedKey);
        if (!is_array($detail)) {
            throw new \RuntimeException('GBIF species/' . $acceptedKey . ' returned non-object JSON');
        }
        $detail['synonym'] = true;
        if (!isset($detail['key'])) {
            $detail['key'] = $acceptedKey;
        }

        return $detail;
    }

    /**
     * @param array<string, mixed> $originalMatch
     * @param list<string> $acceptedRanks
     * @return array{ok: bool, parser: array<string, mixed>, gbif_match_type: string, gbif_rank: string, gbif_resolution: string, gbif_match_note: string}
     */
    private function binomenRetry(
        string $name,
        bool $strict,
        array $acceptedRanks,
        array $originalMatch,
        string $originalMatchType,
        string $rejected,
        string $failResolution
    ): array {
        $bare = self::binomenFromName($name);
        $originalRank = strtoupper((string) ($originalMatch['rank'] ?? ''));
        if ($bare === '' || strcasecmp($bare, trim($name)) === 0) {
            return $this->outcome(false, [], $originalMatchType, $originalRank, $failResolution, $rejected);
        }

        try {
            $retryRaw = $this->speciesMatch($bare, $strict);
            $retryConcept = $this->followAccepted($retryRaw);
        } catch (\Throwable $e) {
            return $this->outcome(
                false,
                [],
                $originalMatchType,
                $originalRank,
                $failResolution,
                $rejected . '; binomen_retry_error:' . $e->getMessage()
            );
        }

        $retryType = strtoupper((string) ($retryRaw['matchType'] ?? ''));
        $retryRank = strtoupper((string) ($retryConcept['rank'] ?? ''));
        $parser = $this->toParserPayload($retryConcept);
        $retryKey = $parser['key'];

        $rankOk = $this->rankAllowed($retryRank, $acceptedRanks);
        if ($acceptedRanks === []) {
            $rankOk = in_array($retryRank, self::SPECIES_RANKS, true);
        }

        if ($retryType === 'EXACT' && $rankOk && $retryKey !== '') {
            $note = $rejected . '; accepted_via_binomen:' . $bare;

            return $this->outcome(true, $parser, $retryType, $retryRank, 'backbone_binomen_retry', $note);
        }

        return $this->outcome(
            false,
            [],
            $originalMatchType,
            $originalRank,
            $failResolution,
            $rejected . '; binomen_retry=' . ($retryRaw['matchType'] ?? '') . '/' . ($retryConcept['rank'] ?? '') . '/' . $retryKey
        );
    }

    /**
     * @param array<string, mixed> $concept
     * @return array<string, mixed>
     */
    private function toParserPayload(array $concept): array
    {
        $rank = strtoupper((string) ($concept['rank'] ?? ''));
        $key = (string) ($concept['key'] ?? $concept['usageKey'] ?? '');
        $canonical = (string) ($concept['canonicalName'] ?? '');
        $scientific = (string) ($concept['scientificName'] ?? '');
        if ($canonical === '') {
            $canonical = $scientific;
        }

        $payload = [
            'key' => $key,
            'canonicalName' => $canonical,
            'scientificName' => $scientific,
            'authorship' => $this->authorshipFrom($concept),
            'rank' => $rank,
            'synonym' => !empty($concept['synonym']),
        ];

        if (in_array($rank, self::BELOW_OR_GENUS, true) && !empty($concept['genus'])) {
            $payload['genus'] = $concept['genus'];
        }
        if (in_array($rank, self::SPECIES_RANKS, true)) {
            $payload['species'] = $concept['species'] ?? $canonical;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function authorshipFrom(array $data): string
    {
        if (!empty($data['authorship'])) {
            return trim((string) $data['authorship']);
        }
        $sci = (string) ($data['scientificName'] ?? '');
        $can = (string) ($data['canonicalName'] ?? '');
        if ($can !== '' && str_starts_with($sci, $can)) {
            return trim(substr($sci, strlen($can)));
        }

        return '';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function isSynonym(array $data): bool
    {
        if (!empty($data['synonym'])) {
            return true;
        }
        $status = strtoupper((string) ($data['status'] ?? $data['taxonomicStatus'] ?? ''));

        return str_contains($status, 'SYNONYM') || $status === 'MISAPPLIED';
    }

    private function looksLikeSpeciesName(string $name): bool
    {
        $stripped = str_replace([' indet.', ' spec.'], '', $name);

        return count(self::nameTokens($stripped)) >= 2;
    }

    /**
     * @param list<string> $acceptedRanks
     */
    private function rankAllowed(string $rank, array $acceptedRanks): bool
    {
        if ($acceptedRanks === []) {
            return $rank !== '';
        }

        return in_array($rank, $acceptedRanks, true);
    }

    /**
     * @param mixed $ranks
     * @return list<string>
     */
    private function normalizeRanks($ranks): array
    {
        if (!is_array($ranks) || $ranks === []) {
            return [];
        }
        $out = [];
        foreach ($ranks as $rank) {
            $value = strtoupper(trim((string) $rank));
            if ($value !== '') {
                $out[] = $value;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $parser
     * @return array{ok: bool, parser: array<string, mixed>, gbif_match_type: string, gbif_rank: string, gbif_resolution: string, gbif_match_note: string}
     */
    private function outcome(
        bool $ok,
        array $parser,
        string $matchType,
        string $rank,
        string $resolution,
        string $note
    ): array {
        return [
            'ok' => $ok,
            'parser' => $parser,
            'gbif_match_type' => $matchType,
            'gbif_rank' => $rank,
            'gbif_resolution' => $resolution,
            'gbif_match_note' => $note,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultHttpGet(string $url): array
    {
        $client = new Client([
            'timeout' => 30,
            'http_errors' => false,
            'headers' => [
                'Accept' => 'application/json',
                'User-Agent' => self::USER_AGENT,
            ],
        ]);
        $response = $client->request('GET', $url);
        $data = json_decode((string) $response->getBody(), true);
        if (!is_array($data)) {
            throw new \RuntimeException('Invalid GBIF JSON');
        }

        return $data;
    }
}
