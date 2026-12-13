<?php

namespace Somms\BV2Observation\Tests\GBIF;

use PHPUnit\Framework\TestCase;
use Somms\BV2Observation\Provider\GBIF\GBIFMatchResolver;
use Somms\BV2Observation\Provider\GBIF\GBIFSpecies;
use Somms\BV2Observation\Provider\GBIF\GBIFSpeciesParser;
use Somms\BV2Observation\Provider\GBIF\GBIFSpeciesProcessor;

final class GBIFMatchResolverTest extends TestCase
{
    public function testAlismaSubspeciesExact(): void
    {
        $resolver = $this->resolver();
        $result = $resolver->resolve(
            'Alisma plantago-aquatica subsp. plantago-aquatica',
            $this->occurrenceMatchOptions()
        );

        $this->assertTrue($result['ok']);
        $this->assertSame('7228264', $result['parser']['key']);
        $this->assertSame('EXACT', $result['gbif_match_type']);
        $this->assertSame('SUBSPECIES', $result['gbif_rank']);
        $this->assertSame('backbone_match', $result['gbif_resolution']);
    }

    public function testCallunaBinomenRetry(): void
    {
        $resolver = $this->resolver();
        $result = $resolver->resolve(
            'Calluna vulgaris (L.) Hill',
            $this->occurrenceMatchOptions()
        );

        $this->assertTrue($result['ok']);
        $this->assertSame('2882482', $result['parser']['key']);
        $this->assertSame('EXACT', $result['gbif_match_type']);
        $this->assertSame('SPECIES', $result['gbif_rank']);
        $this->assertSame('backbone_binomen_retry', $result['gbif_resolution']);
        $this->assertStringContainsString('accepted_via_binomen:Calluna vulgaris', $result['gbif_match_note']);
    }

    public function testMutardaHigherrankGenusUnresolvedWhenRejectEnabled(): void
    {
        $resolver = $this->resolver();
        $result = $resolver->resolve(
            'Mutarda arvensis (L.) D.A.German',
            $this->occurrenceMatchOptions()
        );

        $this->assertFalse($result['ok']);
        $this->assertSame([], $result['parser']);
        $this->assertSame('unresolved_higherrank_genus', $result['gbif_resolution']);
        $this->assertStringContainsString('rejected_genus', $result['gbif_match_note']);
    }

    public function testMutardaGenusAcceptedWhenRejectDisabled(): void
    {
        $resolver = $this->resolver();
        $result = $resolver->resolve('Mutarda arvensis (L.) D.A.German', [
            'reject_genus_keys' => false,
        ]);

        $this->assertTrue($result['ok']);
        $this->assertSame('3042418', $result['parser']['key']);
        $this->assertSame('GENUS', $result['gbif_rank']);
        $this->assertSame('spec.', substr($this->parsedName($result['parser']), -5));
    }

    public function testBlakellaNone(): void
    {
        $resolver = $this->resolver();
        $result = $resolver->resolve('Blakella citriodora', $this->occurrenceMatchOptions());

        $this->assertFalse($result['ok']);
        $this->assertSame('none', $result['gbif_resolution']);
        $this->assertSame('NONE', $result['gbif_match_type']);
    }

    public function testUninomialGenusOkEvenWithRejectGenusKeys(): void
    {
        $resolver = $this->resolver();
        $result = $resolver->resolve('Quercus', [
            'reject_genus_keys' => true,
        ]);

        $this->assertTrue($result['ok']);
        $this->assertSame('2874856', $result['parser']['key']);
        $this->assertSame('GENUS', $result['gbif_rank']);
        $this->assertSame('Quercus spec.', $this->parsedName($result['parser']));
    }

    public function testSynonymFollowsAcceptedUsageKey(): void
    {
        $resolver = $this->resolver();
        $result = $resolver->resolve('Conyza canadensis', $this->occurrenceMatchOptions());

        $this->assertTrue($result['ok']);
        $this->assertSame('3146791', $result['parser']['key']);
        $this->assertSame('Erigeron canadensis', $result['parser']['canonicalName']);
        $this->assertTrue($result['parser']['synonym']);
        $this->assertSame('accepted_via_synonym', $result['gbif_match_note']);
    }

    public function testSpeciesQueryRemoteMatchPopulatesDiagnosticsOnOk(): void
    {
        $species = new GBIFSpecies(
            'Alisma plantago-aquatica subsp. plantago-aquatica',
            '',
            '',
            '',
            $this->resolver()
        );
        $ok = $species->populateFromRemote(new GBIFSpeciesParser(), [
            'gbif_resolution_mode' => 'match',
            'match' => $this->occurrenceMatchOptions(),
        ]);

        $this->assertTrue($ok);
        $this->assertSame('7228264', $species->getRemoteId());
        $diag = $species->getMatchDiagnostics();
        $this->assertSame('EXACT', $diag['gbif_match_type']);
        $this->assertSame('SUBSPECIES', $diag['gbif_rank']);
        $this->assertSame('backbone_match', $diag['gbif_resolution']);
    }

    public function testSpeciesQueryRemoteMatchKeepsDiagnosticsWithoutGenusKeyOnError(): void
    {
        $species = new GBIFSpecies(
            'Mutarda arvensis (L.) D.A.German',
            '',
            '',
            '',
            $this->resolver()
        );
        $ok = $species->populateFromRemote(new GBIFSpeciesParser(), [
            'gbif_resolution_mode' => 'match',
            'match' => $this->occurrenceMatchOptions(),
        ]);

        $this->assertFalse($ok);
        $diag = $species->getMatchDiagnostics();
        $this->assertSame('unresolved_higherrank_genus', $diag['gbif_resolution']);
        $this->assertArrayNotHasKey('gbif_species_id', $diag);
    }

    public function testProcessorRemoteRowIncludesDiagnosticsInMatchMode(): void
    {
        $species = new GBIFSpecies(
            'Alisma plantago-aquatica subsp. plantago-aquatica',
            '',
            '',
            '',
            $this->resolver()
        );
        $species->populateFromRemote(new GBIFSpeciesParser(), [
            'gbif_resolution_mode' => 'match',
            'match' => $this->occurrenceMatchOptions(),
        ]);

        $processor = (new \ReflectionClass(GBIFSpeciesProcessor::class))->newInstanceWithoutConstructor();
        $row = $processor->getRemoteRow($species);

        $this->assertSame('7228264', $row['gbif_species_id']);
        $this->assertSame('EXACT', $row['gbif_match_type']);
        $this->assertSame('SUBSPECIES', $row['gbif_rank']);
        $this->assertSame('backbone_match', $row['gbif_resolution']);
    }

    /**
     * @return array<string, mixed>
     */
    private function occurrenceMatchOptions(): array
    {
        return [
            'reject_genus_keys' => true,
            'binomen_retry' => true,
            'accepted_ranks' => ['SPECIES', 'SUBSPECIES', 'VARIETY', 'FORM'],
        ];
    }

    private function resolver(): GBIFMatchResolver
    {
        $fixtures = dirname(__DIR__) . '/fixtures/gbif_match';

        return new GBIFMatchResolver(function (string $url) use ($fixtures): array {
            if (str_contains($url, '/species/match')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                $name = (string) ($query['name'] ?? '');
                $file = match ($name) {
                    'Alisma plantago-aquatica subsp. plantago-aquatica' => 'alisma_subsp.json',
                    'Calluna vulgaris (L.) Hill' => 'calluna_authored.json',
                    'Calluna vulgaris' => 'calluna_binomen.json',
                    'Mutarda arvensis (L.) D.A.German' => 'mutarda.json',
                    'Mutarda arvensis' => 'mutarda_binomen.json',
                    'Blakella citriodora' => 'blakella.json',
                    'Quercus' => 'quercus_genus.json',
                    'Conyza canadensis' => 'conyza_synonym.json',
                    default => throw new \RuntimeException('Unexpected match name: ' . $name),
                };

                return $this->loadFixture($fixtures . '/' . $file);
            }

            if (preg_match('#/species/(\d+)$#', $url, $m)) {
                return $this->loadFixture($fixtures . '/species_' . $m[1] . '.json');
            }

            throw new \RuntimeException('Unexpected GBIF URL: ' . $url);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function loadFixture(string $path): array
    {
        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($data);

        return $data;
    }

    /**
     * @param array<string, mixed> $parserPayload
     */
    private function parsedName(array $parserPayload): string
    {
        $parser = new GBIFSpeciesParser();
        $parser->setInput($parserPayload);

        return $parser->getSpecies()->getScientificName();
    }

}
