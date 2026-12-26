s/(return self::with_room\(\$service, \$event\);\n\s*\} catch \(\\Throwable \$e\) \{\n\s*)self::discard\(\$service, \$eventid\);/$1/;
