<?php

declare(strict_types=1);

namespace Kern\Companies\Config;

/**
 * One kind of filer in the Ministry of Finance's yearly accounts: the name its data file carries
 * (`web_uu_an` → `web_uu_an2025.txt`) and the name its column dictionary carries. The two usually match,
 * but not always — the IFRS data is `web_ir_an2025.txt` while its dictionary is `web_ir_2025.csv` — so each
 * is named on its own. Matched as a case-insensitive part of the file name.
 */
final readonly class FinancialFile
{
    public function __construct(
        public string $data,
        public string $dictionary,
    ) {
    }
}
