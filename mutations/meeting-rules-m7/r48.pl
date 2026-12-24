s/return \$ids && !in_array\(\(int\)\$googlemeet->id, \$ids, true\);/return (bool)array_diff(\$ids, [(int)\$googlemeet->id]);/;
