s/\(int\)self::local\(\$now, \$timezone\)->format\(\x27G\x27\)/(int)self::local(\$now, core_date::get_server_timezone())->format(\x27G\x27)/;
