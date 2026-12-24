s/            if \(!\$DB->record_exists\(self::TABLE, \$asread\)\) \{\n                return false;\n            \}\n//; s/return \$DB->record_exists\(self::TABLE, \$asread\);/return true;/;
