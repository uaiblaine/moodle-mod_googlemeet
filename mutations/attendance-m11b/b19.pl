s/               JOIN (\{googlemeet_events\} ge ON ge\.id = a\.eventid\n              WHERE a\.googlemeetid = :googlemeetid AND a\.googleuserid)/          LEFT JOIN $1/;
