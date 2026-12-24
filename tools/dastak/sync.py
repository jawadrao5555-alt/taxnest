"""Dastak Live 5.1 worker. Read-only movements by default. One worker per office."""
import argparse
import hashlib
import http.client
import json
import os
import re
import sqlite3
import sys
import time
from contextlib import closing
from functools import partial
from datetime import date, datetime, timedelta, timezone
from pathlib import Path
from urllib.parse import urlsplit

PKT = timezone(timedelta(hours=5))
ROUTE = '/api/hr/dastak/v1/sync'


class Blocked(Exception):
    """Only fixed, non-sensitive diagnostic strings belong here."""


def require(condition, reason='Check the office mapping.'):
    if not condition:
        raise Blocked(reason)


def unique(pairs):
    obj = dict(pairs)
    require(len(obj) == len(pairs), 'Repeated JSON key.')
    return obj


def identity(n):
    return type(n) is int and 0 < n <= 9007199254740991


def day(s):
    require(isinstance(s, str) and re.fullmatch(r'20[0-9]{2}-[0-9]{2}-[0-9]{2}', s))
    return date.fromisoformat(s)


def destination(origin, allow_loopback):
    url = urlsplit(origin)
    require(re.fullmatch(r'https?://[A-Za-z0-9_.-]+(:[0-9]+)?/?', origin)
            and url.hostname and url.port != 0, 'Supply a bare server origin.')
    require(url.scheme == 'https' or (allow_loopback and url.hostname == '127.0.0.1'),
            'HTTPS required except explicit loopback testing.')
    return url


def mapping_hash(cfg):
    rows = [[b['person'], b['code'], b['employee_id'], b['number']]
            for b in sorted(cfg['bindings'], key=lambda b: b['person'])]
    raw = json.dumps([cfg['from'], cfg['until'], rows], separators=(',', ':'), ensure_ascii=False)
    return hashlib.sha256(raw.encode('utf-8')).hexdigest()


def scope(args, now):
    cfg = json.loads(args.config.read_bytes(), object_pairs_hook=unique)['hr_check']
    require(set(cfg) == {'organization_id', 'linked_company_id', 'site', 'from', 'until', 'bindings'})
    require(identity(cfg['organization_id']))
    require(cfg['linked_company_id'] is None or identity(cfg['linked_company_id']))
    for code in (args.source_id, cfg['site']):
        require(isinstance(code, str) and re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.-]{0,49}', code))
    require(day(cfg['from']) <= now.date() <= day(cfg['until']), 'Mapping outside its effective dates.')
    links = cfg['bindings']
    require(isinstance(links, list) and 1 <= len(links) <= 10000)
    seen = {k: set() for k in ('person', 'code', 'employee_id', 'number')}
    for link in links:
        require(isinstance(link, dict) and link.keys() == seen.keys())
        require(identity(link['person']) and identity(link['employee_id']))
        for key, limit in (('code', 22), ('number', 64)):
            s = link[key]
            require(isinstance(s, str) and 0 < len(s) <= limit and s == s.strip() and s.isprintable())
        for k, values in seen.items():
            value = str(link[k]).casefold()
            require(value not in values, 'Duplicate mapping.')
            values.add(value)
    header = {key: cfg[key] for key in ('organization_id', 'linked_company_id', 'site')}
    return dict(header, source_id=args.source_id, mapping_hash=mapping_hash(cfg)), cfg


def post(url, secret, header, route, payload):
    connection = http.client.HTTPSConnection if url.scheme == 'https' else http.client.HTTPConnection
    body = json.dumps(dict(header, **payload), separators=(',', ':'), ensure_ascii=False).encode()
    # Direct to the configured origin. No redirects, proxy discovery, cookies or response logging.
    with closing(connection(url.hostname, url.port, timeout=15)) as client:
        client.request('POST', route, body=body, headers={
            'Authorization': 'Bearer ' + secret, 'Content-Type': 'application/json', 'Accept': 'application/json',
        })
        response = client.getresponse()
        require(response.status == 200, 'Sync HTTP %d. No acknowledgement saved.' % response.status)
        raw = response.read(16385)
    require(len(raw) <= 16384, 'Oversized acknowledgement.')
    reply = json.loads(raw, object_pairs_hook=unique)
    bad = 'Wrong acknowledgement. Batch retained.'
    require(isinstance(reply, dict) and identity(reply.get('organization_id')), bad)
    require('linked_company_id' in reply, bad)
    company = reply['linked_company_id']
    require((company is None or identity(company)) and company == header['linked_company_id'], bad)
    for key in ('organization_id', 'site', 'source_id', 'mapping_hash'):
        require(reply.get(key) == header[key], bad)
    return reply


def send(url, secret, header, events):
    reply = post(url, secret, header, ROUTE, {'events': events})
    bad = 'Wrong acknowledgement. Batch retained.'
    accepted = reply.get('accepted')
    require(isinstance(accepted, list) and all(identity(n) for n in accepted)
            and sorted(accepted) == sorted(e['action_id'] for e in events), bad)


def digest(item):
    raw = json.dumps(item, sort_keys=True, separators=(',', ':'), ensure_ascii=False, allow_nan=False)
    return hashlib.sha256(raw.encode('utf-8')).hexdigest()


def exchange(url, secret, header, item):
    receipt = digest(item)
    reply = post(url, secret, header, '/api/hr/dastak/v1/exchange', {'item': item, 'receipt': receipt})
    bad = 'Invalid exchange reply. No decision applied.'
    require(reply.keys() == header.keys() | {'receipt', 'decision'} and reply['receipt'] == receipt, bad)
    decision = reply['decision']
    if decision is not None:
        require(item['kind'] in ('exit', 'extension') and item['state'] == 'pending'
                and isinstance(decision, dict) and decision.keys() == {'accept', 'note'}
                and type(decision['accept']) is bool and isinstance(decision['note'], str)
                and len(decision['note']) <= 180 and (decision['accept'] or decision['note'].strip())
                and decision['note'].isprintable(), bad)
    return decision


def fingerprint(person, date_text, clock, direction):
    value = json.dumps([person, date_text, clock, direction], separators=(',', ':'))
    return hashlib.sha256(value.encode()).digest()


def prepare(db, args, header, cfg):
    # Open only the checkpoint for writing. SQLite enforces a read-only attachment for the office.
    db.execute('PRAGMA trusted_schema=OFF')
    db.execute('ATTACH DATABASE ? AS office', (args.ledger.resolve().as_uri() + '?mode=ro',))
    # Never initialize sync state in a Dastak office or unrelated database.
    require(not db.execute("""SELECT 1 FROM main.sqlite_master
            WHERE type='table' AND name NOT IN ('target','sent','links','exchanged')""").fetchone(),
            'Use a dedicated state file.')
    db.execute('CREATE TABLE IF NOT EXISTS main.target (id INTEGER PRIMARY KEY, office TEXT)')
    db.execute('CREATE TABLE IF NOT EXISTS main.links (person INTEGER PRIMARY KEY, fingerprint TEXT)')
    db.execute('CREATE TABLE IF NOT EXISTS main.sent (id INTEGER PRIMARY KEY, voided INTEGER NOT NULL, signature BLOB NOT NULL)')
    db.create_function('stamp', 4, fingerprint)
    # Approved additions and date extensions change the digest but preserve checkpoint identity.
    fixed = {key: value for key, value in header.items() if key != 'mapping_hash'}
    target = json.dumps([args.origin.rstrip('/'), str(args.ledger.resolve()), fixed, cfg['from']], sort_keys=True)
    db.execute('INSERT OR IGNORE INTO main.target VALUES(1,?)', (target,))
    require(db.execute('SELECT office FROM main.target WHERE id=1').fetchone()[0] == target,
            'Check the source, destination and original opening date.')
    db.execute('CREATE TEMP TABLE mapped (person INTEGER PRIMARY KEY, code TEXT, employee_id INTEGER, number TEXT)')
    for b in cfg['bindings']:
        link_hash = hashlib.sha256(json.dumps(b, sort_keys=True).encode()).hexdigest()
        db.execute('INSERT OR IGNORE INTO main.links VALUES(?,?)', (b['person'], link_hash))
        require(db.execute('SELECT fingerprint FROM main.links WHERE person=?', (b['person'],)).fetchone()[0]
                == link_hash, 'Reassigned staff link. Review before resync.')
        db.execute('INSERT INTO mapped VALUES(:person,:code,:employee_id,:number)', b)
    require(not db.execute('SELECT person FROM main.links EXCEPT SELECT person FROM mapped LIMIT 1').fetchone(),
            'An enrolled staff link was removed. Review before resync.')


def batch(db, cfg, now):
    # Only the monotonic void flag can change on a 5.1 action. Rescan so an old ID can be voided.
    db.execute('BEGIN')
    require(not db.execute("""SELECT 1 FROM mapped m LEFT JOIN office.staff s ON m.person=s.id
        WHERE s.code IS NULL OR s.code COLLATE BINARY <> m.code LIMIT 1""").fetchone(),
            'Staff ID or code changed. Verify mapping.')
    rows = db.execute("""SELECT a.id AS action_id, a.person, m.code, m.employee_id, m.number,
            a.dt AS day, a.clock, a.way AS direction, a.void <> '' AS voided, k.voided AS previous
        FROM office.actions a JOIN mapped m ON m.person=a.person
        LEFT JOIN main.sent k ON k.id=a.id
        WHERE a.dt BETWEEN ? AND ? AND (k.id IS NULL OR k.voided IS NOT (a.void <> ''))
        ORDER BY a.id LIMIT 100""", (cfg['from'], cfg['until'])).fetchall()
    if not rows:
        # Refuse a fresh heartbeat after a ledger rollback, ID reuse or in-place tampering.
        require(not db.execute("""SELECT 1 FROM main.sent k LEFT JOIN office.actions a ON k.id=a.id
                WHERE a.id IS NULL OR k.signature <> stamp(a.person,a.dt,a.clock,a.way)
                LIMIT 1""").fetchone(), 'Ledger and checkpoint disagree. Review the restored database.')
    events = []
    for row in rows:
        event = dict(row)
        require(event.pop('previous') != 1, 'Previously voided action changed. Review ledger.')
        require(identity(event['action_id']) and event['direction'] in ('IN', 'OUT')
                and event['voided'] in (0, 1), 'Invalid action.')
        day(event['day'])
        require(re.fullmatch(r'(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]', event['clock'])
                and event['day'] + ' ' + event['clock'] <= now.strftime('%Y-%m-%d %H:%M:%S'),
                'Invalid or future movement. Check office time.')
        event['voided'] = bool(event['voided'])
        events.append(event)
    return events


def read_token(path):
    require(not path.is_symlink() and path.is_file() and not (path.stat().st_mode & 0o077),
            'Private token file required (0600).')
    secret = path.read_text(encoding='ascii').strip()
    require(re.fullmatch('[0-9a-f]{64}', secret), 'Check source credential.')
    return secret


def optional_sync(args, db, cfg, url, secret, header):
    # Keep movement polling independent of payroll and approval retries.
    failures = []
    for channel in ('approvals', 'payroll'):
        if not getattr(args, channel, False):
            continue
        if not hasattr(args, 'retry'):
            args.retry = {}
        ready, delay = args.retry.get(channel, (0, args.interval))
        if not args.once and time.monotonic() < ready:
            continue
        try:
            import advanced
            credential = secret
            if channel == 'payroll':
                credential = read_token(args.payroll_token_file)
                require(credential != secret, 'Separate payroll credential required.')
            advanced.run(channel, args, db, cfg, digest,
                         partial(exchange, url, credential, header))
            args.retry.pop(channel, None)
        except (ImportError, Blocked, OSError, sqlite3.Error, ValueError, LookupError, TypeError,
                http.client.HTTPException):
            db.rollback()
            delay = min(300, delay * 2)
            args.retry[channel] = (time.monotonic() + delay, delay)
            failures.append(channel)
    if failures:
        message = 'Movement sync completed. Check ' + ' and '.join(failures) + ' settings or connection.'
        if args.once:
            raise Blocked(message)
        print(message, file=sys.stderr, flush=True)


def sync(args):
    url = destination(args.origin, args.allow_http_loopback)
    require(args.ledger.is_file() and not args.ledger.is_symlink(), 'Check office database.')
    require(not args.state.is_symlink() and (not args.state.exists() or not args.state.samefile(args.ledger)),
            'Separate checkpoint required.')
    secret = read_token(args.token_file)
    header, cfg = scope(args, datetime.now(PKT))
    count = 0
    with closing(sqlite3.connect(args.state.resolve().as_uri(), uri=True, timeout=5)) as db:
        db.row_factory = sqlite3.Row
        with db:
            prepare(db, args, header, cfg)
        while True:
            now = datetime.now(PKT)
            require(day(cfg['from']) <= now.date() <= day(cfg['until']), 'Mapping expired.')
            with db:
                events = batch(db, cfg, now)
            # Release the office read lock before the network call, including the last heartbeat.
            send(url, secret, header, events)
            if not events:
                optional_sync(args, db, cfg, url, secret, header)
                return count
            with db:
                db.executemany('INSERT OR REPLACE INTO main.sent VALUES(?,?,?)', (
                    (e['action_id'], e['voided'], fingerprint(e['person'], e['day'], e['clock'], e['direction']))
                    for e in events
                ))
            count += len(events)


def main():
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ('config', 'ledger', 'state', 'token-file'):
        parser.add_argument('--' + name, type=Path, required=True)
    parser.add_argument('--source-id', required=True)
    parser.add_argument('--origin', required=True)
    parser.add_argument('--interval', type=int, default=30, help='Seconds between polls (5 to 60)')
    parser.add_argument('--once', action='store_true')
    parser.add_argument('--allow-http-loopback', action='store_true', help='Only for 127.0.0.1 test fixtures')
    parser.add_argument('--dastak-dir', type=Path, help='Trusted Dastak Live 5.1 installation')
    parser.add_argument('--approvals', action='store_true', help='Allow HR decisions on local exits and extensions')
    parser.add_argument('--payroll', action='store_true', help='Send closed monthly sign-offs and withdrawals')
    parser.add_argument('--payroll-token-file', type=Path, help='Separate private payroll token (0600)')
    args = parser.parse_args()
    if (args.approvals or args.payroll) and not args.dastak_dir:
        parser.error('Advanced sync requires --dastak-dir.')
    if args.payroll != bool(args.payroll_token_file):
        parser.error('Use --payroll and --payroll-token-file together.')
    if not 5 <= args.interval <= 60:
        parser.error('Interval must be 5 to 60 seconds.')
    delay = args.interval
    while True:
        try:
            count = sync(args)
            if args.once or count:
                print('Acknowledged %d changes and completed heartbeat.' % count, flush=True)
            if args.once:
                return 0
            delay = args.interval
        except (Blocked, OSError, sqlite3.Error, ValueError, KeyError, TypeError, http.client.HTTPException) as exc:
            print(str(exc) if isinstance(exc, Blocked) else 'Sync unavailable. Check settings, database and connection.',
                  file=sys.stderr, flush=True)
            if args.once:
                return 1
            delay = min(300, delay * 2)
        time.sleep(delay)


if __name__ == '__main__':
    sys.exit(main())
