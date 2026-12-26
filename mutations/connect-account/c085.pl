s/if \(\$seconds === null\) \{\s*continue;\s*\}/\$seconds ??= (int)\$row->durationseconds;/;
