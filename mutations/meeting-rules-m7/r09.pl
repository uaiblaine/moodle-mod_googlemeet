s/if \(!\$accepted\) \{\n                self::note\(\$row, \$row->written, \$row->found\);/if (!\$accepted) {\n                self::note(\$row, \$wanted, \$found);/;
