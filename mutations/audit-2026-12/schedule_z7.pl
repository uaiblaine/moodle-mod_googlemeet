s/->modify\(sprintf\('%\+d days', \(int\)round\(\$timeshift \/ DAYSECS\)\)\)/->modify(sprintf('%+d seconds', \$timeshift))/;
