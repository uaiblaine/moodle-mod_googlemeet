s/AND EXISTS \(SELECT 1 FROM \{googlemeet_attendance\} a WHERE a\.eventid \= ge\.id AND a\.matchedby \<\> \:erased\)/AND s.status <> :erased/;
