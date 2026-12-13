<?php

namespace Somms\BV2Observation\Provider\GBIF;

use Somms\BV2Observation\Data\Species;
use Somms\BV2Observation\Parser\ISpeciesParser;
use Somms\BV2Observation\Source\DataSourceInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

class GBIFSpeciesProcessor extends \Somms\BV2Observation\Processor\SpeciesProcessor
{
    function __construct(ISpeciesParser $inputSpeciesParser, DataSourceInterface $inputSource, EventDispatcherInterface $eventDispatcher, $options = [])
    {
        parent::__construct($inputSpeciesParser, new GBIFSpeciesParser(), $inputSource, $eventDispatcher, $options);

    }
    function getRemoteSpecies(Species $species)
    {
        return new GBIFSpecies($species->getScientificName(),$species->getCommonName(), $species->getAuthor());

    }

    function getRemoteRow(Species $species)
    {
        $result = [];
        $result['gbif_species_id'] = $species->getRemoteId();
        $result['gbif_species_name'] = $species->getRemoteScientificName();
        $result['output_species_name_author'] = trim($species->getRemoteScientificName() . ' ' . $species->getRemoteAuthor());
        if ($species instanceof GBIFSpecies) {
            $result = array_merge($result, $species->getMatchDiagnostics());
        }
        return $result;
    }

    protected function processItem(&$inputRow, &$species, $options = [])
    {
        $result = parent::processItem($inputRow, $species, $options);
        if ($result === false && $species instanceof GBIFSpecies) {
            $inputRow = array_merge($inputRow, $species->getMatchDiagnostics());
        }

        return $result;
    }
}
