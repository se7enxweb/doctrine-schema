import re,sys
def split(s):
    out=[];d=0;c='';q=None
    for ch in s:
        if q:
            c+=ch
            if ch==q:q=None
            continue
        if ch in "`\"":q=ch
        if ch=='(':d+=1
        if ch==')':d-=1
        if ch==',' and d==0: out.append(c.strip());c=''
        else:c+=ch
    return out+[c.strip()]
def norm(f):
    r=[]
    for l in open(f):
        m=re.search(r"addSql\('(.*)'\);",l); s=m[1] if m else l.strip()
        if not re.match('CREATE|DROP|ALTER',s): continue
        m=re.match(r'(CREATE TABLE \S+) \((.*)\)( DEFAULT CHARACTER SET.*)$',s)
        r.append((m[1],tuple(sorted(split(m[2]))),m[3]) if m else (s,))
    return sorted(r)
for d in sys.argv[1:]:
    for n in('dump-sql-compare','platform-migrations-diff','migrations-diff','schema-update','schema-update-complete'):
        a,b=norm(f'{d}/before/{n}.txt'),norm(f'{d}/after/{n}.txt')
        tx=open(f'{d}/after/{n}.txt').read()
        print(d[-13:],n,len(a),'statements:','EQUAL' if a==b else 'NOT EQUAL','| names utf8mb4:', 'utf8mb4' in tx, '| changes a character set of an existing table:', bool(re.search(r'CONVERT TO|MODIFY.*CHARACTER|ALTER TABLE \S+ .*(CHANGE|CHARACTER SET|COLLATE)',tx)))
