s/r\.status IN \(:waiting, :nopermission, :failed\)/r.status IN (:nopermission, :failed) AND :waiting = :waiting2/; s/\['waiting' => self::WAITING, /['waiting' => 1, 'waiting2' => 1, /;
