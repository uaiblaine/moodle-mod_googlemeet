s/^( +)\$transaction->rollback\(\$e\);/$1\$transaction->allow_commit(); throw \$e;/m;
