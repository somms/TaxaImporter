<?php

namespace Somms\BV2Observation\DataOutput;

use Somms\BV2Observation\DataOutput\DataOutputInterface;

class CSVDataOutput implements DataOutputInterface
{
    /**
     * @var \SplFileObject
     */
    protected $csvFile;

    /**
     * Column order locked from the first written data row (header keys).
     *
     * @var list<string>|null
     */
    protected $headerKeys = null;

    const DEFAULT_DELIMITER = ',';


    public function __construct(string $csvPath, string $mode)
    {
        $this->csvFile = new \SplFileObject($csvPath, $mode);
    }

    public function put($inputRow)
    {
        if (!is_array($inputRow)) {
            $this->csvFile->fputcsv([$inputRow], self::DEFAULT_DELIMITER);
            return;
        }

        if ($this->headerKeys === null) {
            $this->headerKeys = array_keys($inputRow);
            if ($this->isFileEmpty()) {
                $this->csvFile->fputcsv($this->headerKeys, self::DEFAULT_DELIMITER);
            }
        }

        $ordered = [];
        foreach ($this->headerKeys as $key) {
            $ordered[] = array_key_exists($key, $inputRow) ? $inputRow[$key] : '';
        }
        $this->csvFile->fputcsv($ordered, self::DEFAULT_DELIMITER);
    }

    private function isFileEmpty(): bool
    {
        $path = $this->csvFile->getPathname();
        if (!is_file($path)) {
            return true;
        }
        clearstatcache(true, $path);
        return filesize($path) === 0;
    }
}
