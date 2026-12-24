s/\$row\-\>id \= \$old\-\>id\;/\$DB->delete_records('googlemeet_attendance', ['id' => \$old->id]);/;
