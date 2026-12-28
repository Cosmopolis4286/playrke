<?php

namespace App\Support\Exports;

use App\Support\SafeText;

/** Escribe filas de un CSV con neutralización de fórmulas, cuenta las filas y corta en el tope. */
final class CsvWriter
{
    private int $rows = 0;

    /** @param  resource  $handle */
    public function __construct(private $handle, private readonly int $maxRows)
    {
    }

    public function header(array $headers) : void
    {
        SafeText::putCsv($this->handle, $headers);
    }

    public function row(array $row) : void
    {
        if ($this->rows >= $this->maxRows) {
            throw new ExportRowLimitReached;
        }

        SafeText::putCsv($this->handle, $row);
        $this->rows++;
    }

    /**
     * @param  iterable<mixed>  $source
     * @param  callable(mixed): array  $map
     */
    public function rows(iterable $source, callable $map) : void
    {
        foreach ($source as $item) {
            $this->row(array_values($map($item)));
        }
    }

    public function count() : int
    {
        return $this->rows;
    }

    public function truncationNote() : void
    {
        SafeText::putCsv($this->handle, ["# Exportación cortada en {$this->maxRows} filas. Acota los filtros (fechas, estado…) y vuelve a exportar."]);
    }
}
