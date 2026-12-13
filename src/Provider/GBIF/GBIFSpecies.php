<?php

namespace Somms\BV2Observation\Provider\GBIF;

use duzun\hQuery;

class GBIFSpecies extends \Somms\BV2Observation\Data\RemoteSpecies
{

    public const HTTP_USER_AGENT = 'TaxaImporter-GBIF/1.0';

    protected $synonymValues = [
        'SYNONYM',
        'HETEROTYPIC_SYNONYM',
        'HOMOTYPIC_SYNONYM',
        'INTERMEDIATE_RANK_SYNONYM',
        'MISAPPLIED',
        'PROPARTE_SYNONYM'
    ];

    private bool $matchMode = false;

    /** @var array{gbif_match_type?: string, gbif_rank?: string, gbif_resolution?: string, gbif_match_note?: string} */
    private array $matchDiagnostics = [];

    private ?GBIFMatchResolver $matchResolver;

    public function __construct(
        string $scientificName,
        string $commonName,
        string $author = '',
        string $originId = '',
        ?GBIFMatchResolver $matchResolver = null
    ) {
        parent::__construct($scientificName, $commonName, $author, $originId);
        $this->matchResolver = $matchResolver;
    }

    public function queryRemoteSource($speciesName, $author = null, $options = []): mixed
    {
        $mode = strtolower((string) ($options['gbif_resolution_mode'] ?? 'search'));
        if ($mode === 'match') {
            return $this->queryMatch($options['match'] ?? []);
        }

        return $this->querySearch($author, $options);
    }

    /**
     * @return array{gbif_match_type: string, gbif_rank: string, gbif_resolution: string, gbif_match_note: string}|array{}
     */
    public function getMatchDiagnostics(): array
    {
        if ($this->matchDiagnostics === []) {
            return [];
        }

        return [
            'gbif_match_type' => (string) ($this->matchDiagnostics['gbif_match_type'] ?? ''),
            'gbif_rank' => (string) ($this->matchDiagnostics['gbif_rank'] ?? ''),
            'gbif_resolution' => (string) ($this->matchDiagnostics['gbif_resolution'] ?? ''),
            'gbif_match_note' => (string) ($this->matchDiagnostics['gbif_match_note'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $matchOptions
     */
    private function queryMatch(array $matchOptions): mixed
    {
        $this->matchMode = true;
        $name = str_replace([' indet.', ' spec.'], '', $this->scientificName);
        $resolved = $this->resolver()->resolve($name, $matchOptions);
        $this->matchDiagnostics = [
            'gbif_match_type' => $resolved['gbif_match_type'] ?? '',
            'gbif_rank' => $resolved['gbif_rank'] ?? '',
            'gbif_resolution' => $resolved['gbif_resolution'] ?? '',
            'gbif_match_note' => $resolved['gbif_match_note'] ?? '',
        ];
        if (empty($resolved['ok'])) {
            return false;
        }

        return $resolved['parser'];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function querySearch($author, array $options): mixed
    {
        $this->matchMode = false;
        $this->matchDiagnostics = [];

        $authorSearch = $options['author_search'] ?? false;

        // By default it searches in the GBIF taxonomy backbone
        $datasetKey = $options['datasetKey'] ?? 'd7dddbf4-2cf0-4f39-9b2a-bb099caae36c';

        $headers = [
            'Accept' => 'application/json, text/html,application/xhtml+xml;q=0.9,*/*;q=0.8',
            'User-Agent' => self::HTTP_USER_AGENT,
        ];

        $GBIFscientificName = str_replace([' indet.', ' spec.'], '', $this->scientificName);
        $searchString = $GBIFscientificName;
        if ($author != null && $authorSearch){
            $searchString .= ' ' . $author;
        }

        $URL = "https://api.gbif.org/v1/species/search?q=" . urlencode($searchString) . "&datasetKey=$datasetKey";
        $doc = hQuery::fromUrl($URL, $headers);

        if ($doc->text() != '') {
            $data = json_decode($doc, true);
            if ($data && isset($data['results']) && count($data['results']) > 0) {
                foreach ($data['results'] as $result) {
                    $synonymData = false;
                    // Verificamos si la especie está aceptada
                    if ($result['taxonomicStatus'] != 'ACCEPTED' || $result['origin'] != 'SOURCE' ||
                        (isset($result['canonicalName']) && $result['canonicalName'] != $GBIFscientificName)

                    ) {

                        if (in_array($result['taxonomicStatus'], $this->synonymValues) &&
                            ($result['key'] == ($result['nubKey'] ?? '')) && $result['canonicalName'] == $GBIFscientificName
                        ) {
                            // Esto es un sinónimo y tendríamos que traernos el sinónimo
                            $synonymData = hQuery::fromUrl(
                                'https://api.gbif.org/v1/species/' . $result['acceptedKey'],
                                $headers
                            );
                            if ($synonymData->text() != '') {
                                $result = json_decode($synonymData, true);
                                $result['synonym'] = true;
                            }
                        } else {
                            continue;
                        }
                    }
                    return $result;
                }
            }


        }
        return false;
    }

    private function resolver(): GBIFMatchResolver
    {
        if ($this->matchResolver === null) {
            $this->matchResolver = new GBIFMatchResolver();
        }

        return $this->matchResolver;
    }

    protected function validMatch() : bool
    {
        if ($this->matchMode) {
            return $this->remoteId !== '';
        }

        $result = false;

        if ($this->scientificName == $this->remoteScientificName) {
            $result = true;
        } else {
            $stripedOriginals = str_replace([' indet.', ' spec.'], '', [$this->scientificName, $this->remoteScientificName]);
            if ($stripedOriginals[0] == $stripedOriginals[1]) {
                $result = true;
            }
        }

        return $result;

    }
}
