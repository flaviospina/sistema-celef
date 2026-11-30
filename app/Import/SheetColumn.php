<?php
// app/Import/SheetColumn.php — utilidades de coluna de planilha
declare(strict_types=1);

namespace App\Import;

final class SheetColumn
{
    /** 1 → A, 27 → AA */
    public static function letter(int $index): string
    {
        return \App\Google\SheetsClient::colLetter($index);
    }
}
