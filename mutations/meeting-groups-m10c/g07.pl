s/(function link_candidates\(.*?)\$matchable = service::get_matchable\(\$googlemeet\);/$1\$matchable = self::let_in(\$googlemeet, service::get_matchable(\$googlemeet));/s;
