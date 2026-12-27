s/\$completed = \$p && !empty\(\$p->completed\);/\$completed = \$p && (!empty(\$p->completed) || !empty(\$p->markedviewed));/;
