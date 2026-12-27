s/\$completed = \$progress && !empty\(\$progress->completed\);/\$completed = \$progress && (!empty(\$progress->completed) || !empty(\$progress->markedviewed));/;
