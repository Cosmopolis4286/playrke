<?php

namespace App\Support\Exports;

/** Se lanza al llegar al tope de filas de un export; CsvExport la captura y cierra el archivo con un aviso. */
final class ExportRowLimitReached extends \RuntimeException
{
}
