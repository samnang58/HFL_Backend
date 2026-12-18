"""Hash deterministic MySQL 8.4 dump output, tolerating only redundant utf8mb4 clauses."""
import hashlib, re, sys
# Invoke only after checking that the schema contains base tables and no routines/triggers.
column = re.compile(rb"^(  `[A-Za-z0-9_]+` (?:(?:var)?char\([0-9]+\)|(?:tiny|medium|long)?text|(?:enum|set)\((?:'(?:[^'\\]|\\.|'')*',?)+\))) CHARACTER SET utf8mb4(?= COLLATE utf8mb4_[a-z0-9_]+[ ,\r\n])")
def digest(stream):
    result = hashlib.sha256()
    inside = False
    for line in stream:
        if line.startswith(b'CREATE TABLE `'):
            inside = True
        elif line.startswith(b') ENGINE='):
            inside = False
        elif inside:
            line = column.sub(rb'\1',line)
        result.update(line)
    if inside:
        raise ValueError('Incomplete schema')
    return result.hexdigest()
if __name__ == '__main__':
    print(digest(sys.stdin.buffer))
