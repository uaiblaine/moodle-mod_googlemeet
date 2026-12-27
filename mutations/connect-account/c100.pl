s/AND c\.contextlevel = :contextlevel\n(\s+)WHERE a\.userid = :userid/AND c.contextlevel = :contextlevel\n$1WHERE a.userid = -1 * :userid/;
