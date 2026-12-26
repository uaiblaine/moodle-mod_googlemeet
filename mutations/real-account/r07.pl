s/ else \{(\n *\$first = schedule_zone::first_class[^\n]*\n *\/\/[^\n]*\n *)\$defaultvalues \+= (\$first \+ [^;]*);/\n        {$1\$defaultvalues = $2 + \$defaultvalues;/;
