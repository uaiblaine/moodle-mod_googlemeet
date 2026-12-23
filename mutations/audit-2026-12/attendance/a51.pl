s/\$select \= \'id \= \:id AND deleted \= 0 AND \' \. self\:\:not_erased_sql\(\)\;/\$select = 'id = :id AND deleted = 0';/;
