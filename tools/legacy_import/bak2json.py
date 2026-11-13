#!/usr/bin/env python3
"""
Read a Microsoft SQL Server .bak (full database backup, uncompressed, SQL 2008+) WITHOUT SQL Server
and dump every non-empty user table to JSON:  {"source":..., "tables": {name: {"columns":[...], "rows":[...]}}}

  python3 bak2json.py VENDHAN_06-11-26.bak legacy.json

If the .bak holds several appended backups, the newest one is used.
Out-of-row LOB values (text / varchar(max) stored off-row) are not decoded and come out as null.
"""
import sys, struct, json, re, datetime, collections
from decimal import Decimal
PS = 8192
class DB:
    def __init__(self, path, lo, hi):
        d = open(path, 'rb').read()
        self.pages = {}
        for off in range(lo, hi - PS, 512):
            h = d[off:off+96]
            if h[0] != 1 or h[1] not in (1,2,3,4,8,9,10,11,13,15,16,17): continue
            pid, fid = struct.unpack_from('<IH', h, 32)
            if fid != 1 or struct.unpack_from('<H', h, 22)[0] > 2000: continue
            self.pages[pid] = d[off:off+PS]
        self.byau = collections.defaultdict(list)
        for pid, p in self.pages.items():
            self.byau[self.au(p)].append(pid)
    @staticmethod
    def au(p):
        idx = struct.unpack_from('<H', p, 6)[0]; obj = struct.unpack_from('<i', p, 24)[0]
        return (idx << 48) | ((obj & 0xffffffff) << 16)
    @staticmethod
    def hdr(p):
        return dict(type=p[1], next=struct.unpack_from('<I', p, 16)[0], prev=struct.unpack_from('<I', p, 8)[0],
                    slots=struct.unpack_from('<H', p, 22)[0], level=p[3])
    def records(self, pid, ghosts=False):
        p = self.pages[pid]; n = self.hdr(p)['slots']
        for i in range(n):
            off = struct.unpack_from('<H', p, PS - 2 - 2*i)[0]
            if off == 0: continue
            rt = (p[off] >> 1) & 7
            if rt in (5, 6, 7) and not ghosts: continue
            yield i, rt, off, p
def split(p, off):
    """FixedVar record -> (fixed bytes, ncols, nullbitmap int, [var col bytes], complex flags)"""
    sa = p[off]
    fend = struct.unpack_from('<H', p, off + 2)[0]
    fixed = p[off+4: off+fend]
    ncol = struct.unpack_from('<H', p, off + fend)[0]
    nb = (ncol + 7) // 8
    nulls = int.from_bytes(p[off+fend+2: off+fend+2+nb], 'little') if sa & 0x10 else 0
    pos = off + fend + 2 + (nb if sa & 0x10 else 0)
    var = []
    if sa & 0x20:
        nv = struct.unpack_from('<H', p, pos)[0]; pos += 2
        start = pos + 2*nv
        for k in range(nv):
            e = struct.unpack_from('<H', p, pos + 2*k)[0]
            cplx = bool(e & 0x8000); e &= 0x7fff
            var.append((p[off+start-off: off+e] if False else p[start:off+e], cplx))
            start = off + e
    return fixed, ncol, nulls, var

def rows(db, au):
    for pid in sorted(db.byau[au]):
        if db.pages[pid][1] != 1: continue
        for i, rt, off, p in db.records(pid):
            if rt in (0,1): yield (pid, i), split(p, off)
def load(path, lo, hi):
    db = DB(path, lo, hi)
    aus = collections.defaultdict(list)  # ownerid(rowset) -> [(type, auid, pgfirst, pgfirstiam)]
    for _, (f, n, nl, v) in rows(db, 7<<16):
        auid, typ, owner = struct.unpack_from('<QBQ', f, 0)
        aus[owner].append((typ, auid))
    rowsets = collections.defaultdict(list)  # objid -> [(indexid, rowsetid)]
    for _, (f, n, nl, v) in rows(db, 5<<16):
        rsid, ot, major, minor = struct.unpack_from('<QBii', f, 0)
        rowsets[major].append((minor, rsid))
    objs = {}
    for _, (f, n, nl, v) in rows(db, (1<<48)|(34<<16)):
        oid = struct.unpack_from('<i', f, 0)[0]; typ = f[13:15].decode()
        objs[oid] = (v[0][0].decode('utf-16le'), typ.strip())
    cols = collections.defaultdict(dict)
    for _, (f, n, nl, v) in rows(db, (1<<48)|(41<<16)):
        oid, number, colid, xtype, utype, length, prec, scale = struct.unpack_from('<ihiBihBB', f, 0)
        if number != 0: continue
        cols[oid][colid] = dict(name=v[0][0].decode('utf-16le') if v else '', xtype=xtype, length=length, prec=prec, scale=scale)
    rsc = collections.defaultdict(dict)
    for _, (f, n, nl, v) in rows(db, 3<<16):
        rsid, rscolid, hbcolid, rcmod, ti, cid, ordkey, maxinrow, status, offset, nullbit = struct.unpack_from('<QiiQiihhiii', f, 0)
        rsc[rsid][rscolid] = dict(rscolid=rscolid, offset=struct.unpack('<h', struct.pack('<H', offset & 0xffff))[0], nullbit=nullbit, status=status, ti=ti)
    return db, aus, rowsets, objs, cols, rsc

def newest_set(path):
    """Byte range of the newest backup set (MTF SSET ... ESET blocks)."""
    d = open(path, 'rb').read()
    ssets = [m.start() for m in re.finditer(b'SSET', d) if m.start() % 512 == 0]
    starts = [ssets[0]] + [s for p, s in zip(ssets, ssets[1:]) if s - p > 1_000_000 or False]
    esets = [m.start() for m in re.finditer(b'ESET', d) if m.start() % 512 == 0]
    lo = starts[-1]
    hi = max([e for e in esets if e > lo] or [len(d)])
    return lo, hi, len(starts)

if __name__ == '__main__':
    lo, hi, nsets = newest_set(sys.argv[1])
    db, aus, rowsets, objs, cols, rsc = load(sys.argv[1], lo, hi)
    SKIP = {'tblusers', 'tblsettings', 'tblwebupload', 'tblpassword'}   # login / SMS / FTP credentials

    FIXED = {127: 8, 48: 1, 56: 4, 59: 4, 62: 8, 61: 8, 40: 3, 52: 2, 104: 1}
    def dec_fixed(xt, c, b):
        if xt == 127: return struct.unpack('<q', b)[0]
        if xt == 56: return struct.unpack('<i', b)[0]
        if xt == 52: return struct.unpack('<h', b)[0]
        if xt == 48: return b[0]
        if xt == 104: return b[0] & 1
        if xt == 59: return round(struct.unpack('<f', b)[0], 6)
        if xt == 62: return struct.unpack('<d', b)[0]
        if xt == 61:
            t, d = struct.unpack('<Ii', b)
            return str(datetime.datetime(1900,1,1) + datetime.timedelta(days=d, seconds=round(t/300, 3)))[:19]
        if xt == 40:
            return str(datetime.date(1,1,1) + datetime.timedelta(days=int.from_bytes(b, 'little')))
        if xt in (106, 108):
            v = int.from_bytes(b[1:], 'little'); v = v if b[0] == 1 else -v
            return str(Decimal(v).scaleb(-c['scale']))
        if xt == 175: return b.decode('cp1252').rstrip()
        if xt == 239: return b.decode('utf-16le').rstrip()
        raise ValueError(xt)
    def dec_var(xt, b):
        if xt in (167, 175, 35): return b.decode('cp1252')
        if xt in (231, 239, 99): return b.decode('utf-16le', 'replace')
        return b.hex()
    out = {}; schema = {}; problems = collections.Counter()
    for oid, (name, typ) in objs.items():
        if typ != 'U' or name in SKIP: continue
        rs = [r for m, r in rowsets[oid] if m in (0, 1)]
        if not rs: continue
        rsid = rs[0]; phys = rsc[rsid]
        data = []
        for t, au in aus[rsid]:
            if t != 1: continue
            for (pid, slot), (f, n, nulls, var) in rows(db, au):
                rec = {}
                for cid, c in cols[oid].items():
                    pc = phys.get(cid)
                    if pc is None: problems[(name, c['name'], 'nophys')] += 1; continue
                    if (pc['ti'] & 0xff) != c['xtype']: problems[(name, c['name'], 'typemismatch')] += 1
                    nb = pc['nullbit']
                    if nb > 0 and (nulls >> (nb - 1)) & 1: rec[c['name']] = None; continue
                    xt = c['xtype']; off = pc['offset']
                    if off > 0:
                        ln = c['length'] if xt in (106,108,175,239) else FIXED[xt]
                        rec[c['name']] = dec_fixed(xt, c, f[off-4: off-4+ln])
                    else:
                        k = -off - 1
                        if k >= len(var): rec[c['name']] = None; continue
                        b, cplx = var[k]
                        if cplx: rec[c['name']] = None; problems[(name, c['name'])] += 1; continue
                        rec[c['name']] = dec_var(xt, b)
                data.append(rec)
        if data:
            out[name] = data
            schema[name] = [dict(name=c['name'], xtype=c['xtype'], length=c['length'], prec=c['prec'], scale=c['scale']) for k, c in sorted(cols[oid].items())]
    for r in out.get('tblcompany', []): r['password'] = None
    json.dump({'source': sys.argv[1], 'backup_sets': nsets, 'tables': {t: {'columns': schema[t], 'rows': out[t]} for t in out}},
              open(sys.argv[2], 'w'), default=str)
    for k, v in sorted(out.items()): print(k, len(v))
    print('backup sets in file:', nsets, '(using newest)')
    print('not decoded (off-row LOB / other):', dict(problems))
