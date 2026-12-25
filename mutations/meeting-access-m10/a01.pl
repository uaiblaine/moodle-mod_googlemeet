s/return \$rule === self::ACCESS \? \[self::KEEP, self::ON\] : \[self::KEEP, self::ON, self::OFF\];/return [self::KEEP, self::ON, self::OFF];/;
