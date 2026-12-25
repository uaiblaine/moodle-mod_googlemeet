s/(function narrow\(.*?)catch \(\\coding_exception \| \\Error \$e\)/$1catch (\\OutOfRangeException \$e)/s;
