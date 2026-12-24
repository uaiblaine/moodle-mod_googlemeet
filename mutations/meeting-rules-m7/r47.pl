s/(    meeting_rules::release\(\$googlemeetrecord\);\n)(.*?)(    \$DB->delete_records\('googlemeet_sync_log')/$2$1$3/s;
