s/(function link_candidates\(.*?)\$candidates = service::get_candidates\(\$googlemeet\);/$1\$candidates = self::let_in(\$googlemeet, service::get_candidates(\$googlemeet));/s;
