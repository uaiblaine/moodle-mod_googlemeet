s/return \$passes === null \? null\s*: self::union_seconds\(array_merge\(\$counted, \$passes\)\) - self::union_seconds\(\$counted\);/return \$passes === null ? null : self::union_seconds(\$passes);/;
