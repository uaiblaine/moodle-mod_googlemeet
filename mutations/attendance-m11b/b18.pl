s/\$canpair = \$this->canmanage && \$participants;/\$canpair = \$this->canmanage \&\& in_array(report::ROW_UNMATCHED, array_column(\$this->rows, 'kind'), true);/;
