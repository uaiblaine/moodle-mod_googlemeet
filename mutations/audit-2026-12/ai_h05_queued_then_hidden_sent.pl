s/\(aa\.status = :pending AND r\.visible = 1 AND r\.placement = :main\)/(aa.status = :pending AND :main <> '')/;
