<?php

namespace Somms\BV2Observation\Provider\GBIF;

use Somms\BV2Observation\Parser\AbstractSpeciesParser;

class GBIFSpeciesParser extends AbstractSpeciesParser
{

    protected function parseInput()
    {
        $taxonName = $this->input['canonicalName']
            ?? $this->input['scientificName']
            ?? null;
        if ($taxonName === null && !empty($this->input['higherClassificationMap']) && is_array($this->input['higherClassificationMap'])) {
            $taxonName = end($this->input['higherClassificationMap']);
        }
        $taxonName = (string) $taxonName;

        // Ahora le ponemos el epíteto en función de su grado

        if(!isset($this->input['species'])){
            if(!isset($this->input['genus'])){
                $taxonName .= " indet.";
            }
            else{
                $taxonName .= " spec.";
            }
        }
        $species = new GBIFSpecies($taxonName, '', (string) ($this->input['authorship'] ?? ''));
        $species->setRemoteId((string) ($this->input['key'] ?? ''));
        return $species;
    }
}
