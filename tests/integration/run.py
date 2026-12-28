#!/usr/bin/env python3
"""End-to-end test against a throwaway Nextcloud with the groupfolders app.

If the Recognize app is enabled, the Photos app integration is tested too.

Usage: run.py URL ADMIN_PASSWORD SHELL_COMMAND...
SHELL_COMMAND opens a shell as the web server user in the Nextcloud directory, e.g.
podman exec -i -u www-data nextcloud sh
Never point this at a real server: it creates users, tags and files.
"""
import base64, hashlib, http.cookiejar, io, json, re, shlex, struct, subprocess, sys, time, urllib.error, urllib.request, zipfile
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

URL, ADMIN_PW = sys.argv[1], sys.argv[2]
SHELL = subprocess.Popen(sys.argv[3:], stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True)
SESSIONS = {}
PW = 'test-User-9x7'
RUN = str(int(time.time()))[-6:]
ALICE, BOB, READER, EVE = (n + RUN for n in ('alice', 'bob', 'reader', 'eve'))
XMP = (Path(__file__).parent.parent / 'data/digikam.xmp').read_text()
SCAN = base64.b64decode(  # 8x8 grey JPEG
    '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/'
    'wAALCAAIAAgBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AVN//2Q==')
failed = 0


def check(name, ok, detail=''):
    global failed
    failed += not ok
    print(('ok    ' if ok else 'FAIL  ') + name + ('' if ok else f'  {detail}'), flush=True)


def occ(*args):
    """One shell for all calls, starting a container process each time is slow"""
    SHELL.stdin.write('php occ ' + shlex.join(args) + ' 2>&1 </dev/null; echo; echo __END__\n')
    SHELL.stdin.flush()
    lines = []
    while (line := SHELL.stdout.readline()) not in ('__END__\n', ''):
        lines.append(line)
    return ''.join(lines).strip()


def request(user, method, path, body=None, headers=None, pw=PW):
    # A session per user, checking a password is slow on purpose
    if user not in SESSIONS:
        jar = urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar())
        SESSIONS[user] = urllib.request.build_opener(jar)
    data = body if isinstance(body, bytes) else None if body is None else json.dumps(body).encode()
    h = {'Authorization': 'Basic ' + base64.b64encode(f'{user}:{pw}'.encode()).decode(), 'OCS-APIRequest': 'true',
         'Accept': 'application/json', 'Content-Type': 'application/json', **(headers or {})}
    try:
        with SESSIONS[user].open(urllib.request.Request(URL + path, data, h, method=method), timeout=30) as r:
            return r.status, r.read(), r.headers
    except urllib.error.HTTPError as e:
        return e.code, e.read(), e.headers


def api(user, method, path, body=None):
    status, data, _ = request(user, method, '/index.php/apps/filemetadata/api' + path, body)
    return status, json.loads(data or b'null') if data[:1] in b'[{n' else data[:200]


def ids(user, path):
    status, files = api(user, 'GET', path)
    return [f['fileId'] for f in files] if status == 200 else status


def ocs(method, path, body=None, user='admin', pw=ADMIN_PW):
    status, data, _ = request(user, method, path + '?format=json', body, pw=pw)
    if status >= 300:
        raise SystemExit(f'{method} {path}: {status} {data[:300]}')
    return json.loads(data)['ocs']['data'] if data else None


def jpeg(xmp):
    payload = b'http://ns.adobe.com/xap/1.0/\0' + xmp.encode()
    return SCAN[:2] + b'\xff\xe1' + struct.pack('>H', len(payload) + 2) + payload + SCAN[2:]


def dav(user, name):
    return f'/remote.php/dav/files/{user}/{FOLDER}/{name}'


def put(user, name, data):
    status, body, headers = request(user, 'PUT', dav(user, name), data, {'Content-Type': 'image/jpeg'})
    return status, int(headers.get('OC-FileId', '0')[:8] or 0)


def get(user, name):
    return request(user, 'GET', dav(user, name))[1].decode('utf-8', 'replace')


def tags(file_id):
    """name => id, read as admin of all tags assigned to the file"""
    body = b'<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:id/><oc:display-name/></d:prop></d:propfind>'
    import xml.etree.ElementTree as ET
    _, data, _ = request(ALICE, 'PROPFIND', f'/remote.php/dav/systemtags-relations/files/{file_id}', body, {'Depth': '1', 'Content-Type': 'application/xml'})
    ns = '{http://owncloud.org/ns}'
    return {n.text: r.find(f'.//{ns}id').text for r in ET.fromstring(data) if (n := r.find(f'.//{ns}display-name')) is not None and n.text}


def sync():
    return occ('filemetadata:sync', ALICE)


def parallel(*calls):
    with ThreadPoolExecutor(4) as pool:
        return [f.result() for f in [pool.submit(c) for c in calls]]


def names(user):
    status, people = api(user, 'GET', '/people')
    return sorted(p['name'] for p in people) if status == 200 else status


# ---- setup
FOLDER = 'Photos' + RUN
GROUP, READERS = 'family' + RUN, 'readers' + RUN
for g in (GROUP, READERS):
    ocs('POST', '/ocs/v2.php/cloud/groups', {'groupid': g})
for user, groups in ((ALICE, [GROUP]), (BOB, [GROUP]), (READER, [READERS]), (EVE, [])):
    ocs('POST', '/ocs/v2.php/cloud/users', {'userid': user, 'password': PW, 'groups': groups})
folder_id = occ('groupfolders:create', FOLDER).strip().split()[-1]
occ('groupfolders:group', folder_id, GROUP, 'read', 'write', 'share', 'delete')
occ('groupfolders:group', folder_id, READERS, 'read')

long_tag = 'Very long tag ' * 6 + 'Ende'
photo = jpeg(XMP.replace('<rdf:li>Places/Köln</rdf:li>', f'<rdf:li>Places/Köln</rdf:li><rdf:li>Winter</rdf:li><rdf:li>{long_tag}</rdf:li>'))
status, file_id = put(ALICE, 'a.jpg', photo)
check('upload into the group folder', status in (201, 204) and file_id > 0, status)

# ---- reading
status, body = api(ALICE, 'PUT', '/settings', {'folder': '/nope'})
check('unknown folder is rejected', status == 400, (status, body))
status, body = api(ALICE, 'PUT', '/settings', {'folder': FOLDER})
check('one member chooses the group folder', status == 200, (status, body))
out = sync()
t = tags(file_id)
check('only custom tags of the top level become Nextcloud tags', len(t) == 2 and 'Winter' in t, (out, t))
check('a long tag gets a short name', any(n.startswith('…') and n[:-8].endswith('Ende') for n in t), t)
seen = parallel(*[lambda u=u: names(u) for u in (ALICE, BOB, READER, EVE)])
check('the member sees the people', seen[0] == ['Alice', 'Bob'], seen)
check('other members see them without any setup', seen[1] == ['Alice', 'Bob'], seen)
check('read-only members see them', seen[2] == ['Alice', 'Bob'], seen)
for user in (ALICE, READER):
    check('labels are shown in the app', api(user, 'GET', '/labels')[1] == {'rating': {'4': 1}, 'color': {'2': 1}, 'pick': {'3': 1}}, api(user, 'GET', '/labels'))
counts = {t['path']: t['count'] for t in api(READER, 'GET', '/tags')[1]}
check('nested tags are shown in the app, without people', counts.get('Places') == 1 and counts.get('Places/Köln') == 1 and long_tag in counts and not any(p.startswith('People') for p in counts), counts)
check('a tag includes the photos of tags below it', all(ids(READER, '/tags/files?path=' + urllib.request.quote(p)) == [file_id] for p in ('Places', 'Places/Köln')))
check('outsiders see no tags', api(EVE, 'GET', '/tags')[1] == [] and ids(EVE, '/tags/files?path=Places') == [])
check('photos by label', ids(BOB, '/labels/rating/4') == [file_id])
check('outsiders see no labels', api(EVE, 'GET', '/labels')[1] == {'rating': {}, 'color': {}, 'pick': {}} and ids(EVE, '/labels/rating/4') == [])
check('outsiders see nothing', seen[3] == [], seen)
check('outsiders cannot open the photo', api(EVE, 'GET', f'/files/{file_id}')[0] == 404)
check('the photo is unchanged', get(ALICE, 'a.jpg').encode() == photo.decode('utf-8', 'replace').encode())

# ---- a change made in digiKam (same byte length, so the JPEG stays valid)
put(BOB, 'a.jpg', photo.replace('Places/Köln'.encode(), 'Places/Essen'.encode()).replace(b'Winter', b'Sommer'))
sync()
t2 = tags(file_id)
check('a tag changed in digiKam is replaced', 'Sommer' in t2 and 'Winter' not in t2 and len(t2) == 2, t2)
check('and also in the app', ids(READER, '/tags/files?path=Places/Essen') == [file_id] and ids(READER, '/tags/files?path=' + urllib.request.quote('Places/Köln')) == [])
sync()
check('a second sync changes nothing', tags(file_id) == t2, tags(file_id))

# ---- photos are never changed
def file_hashes():
    return {name: hashlib.sha256(request(ALICE, 'GET', dav(ALICE, name))[1]).hexdigest() for name in ('a.jpg', 'b.jpg')}


put(BOB, 'b.jpg', jpeg(XMP.replace('Alice', 'Dora')))
sync()
originals = file_hashes()
rel = f'/remote.php/dav/systemtags-relations/files/{file_id}/'
request(BOB, 'DELETE', rel + t2['Sommer'])
_, _, h = request(BOB, 'POST', '/remote.php/dav/systemtags/', {'name': 'New ' + RUN, 'userVisible': True, 'userAssignable': True})
request(BOB, 'PUT', rel + h['Content-Location'].rsplit('/', 1)[1])
put(ALICE, 'a.jpg', request(ALICE, 'GET', dav(ALICE, 'a.jpg'))[1] + b' ')
put(ALICE, 'a.jpg', request(ALICE, 'GET', dav(ALICE, 'a.jpg'))[1][:-1])
sync()
t3 = tags(file_id)
check('a tag removed in Nextcloud comes back from the photo', 'Sommer' in t3, t3)
check('a tag added in Nextcloud stays there', 'New ' + RUN in t3 and len(t3) == 3, t3)
check('names and labels cannot be changed', api(BOB, 'POST', '/people/rename', {'name': 'Bob', 'newName': 'X'})[0] in (404, 405)
      and api(BOB, 'PUT', f'/files/{file_id}/labels/rating', {'value': 1})[0] in (404, 405))

# A nested tag that someone adds by hand, although the photo has it in digiKam too
_, _, h = request(BOB, 'POST', '/remote.php/dav/systemtags/', {'name': 'Places/Essen', 'userVisible': True, 'userAssignable': True})
nested_id = h['Content-Location'].rsplit('/', 1)[1] if 'Content-Location' in h else tags(file_id)['Places/Essen']
request(BOB, 'PUT', rel + nested_id)
for _ in range(2):
    put(ALICE, 'a.jpg', request(ALICE, 'GET', dav(ALICE, 'a.jpg'))[1])
    sync()
check('a nested tag added by hand stays', 'Places/Essen' in tags(file_id), tags(file_id))

# A person who is only tagged. The photo is synced before the app knows that this is a person.
# People are remembered, so every run needs a new one
EMIL = 'Emil' + RUN
_, tagged_id = put(ALICE, '0.jpg', jpeg(XMP.replace('mwg-rs:Type="Face"', 'mwg-rs:Type="x"').replace('<mwg-rs:Type>Face', '<mwg-rs:Type>x').replace('Alice', EMIL).replace('MP:RegionInfo', 'MP:Nothing')))
sync()
app_tags = lambda: [t['path'] for t in api(READER, 'GET', '/tags')[1]]
check('unknown people are ordinary tags at first', 'People/' + EMIL in app_tags(), app_tags())
put(ALICE, 'e.jpg', jpeg(XMP.replace('Alice', EMIL)))
sync()
check('later they move to the people', 'People/' + EMIL not in app_tags() and tagged_id in ids(READER, '/people/files?name=' + EMIL), app_tags())
# ---- other kinds of files
def odt(title, *keywords):
    data = io.BytesIO()
    with zipfile.ZipFile(data, 'w') as z:
        z.writestr('mimetype', 'application/vnd.oasis.opendocument.text')
        z.writestr('meta.xml', '<o:document-meta xmlns:o="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:m="urn:oasis:names:tc:opendocument:xmlns:meta:1.0"'
            ' xmlns:dc="http://purl.org/dc/elements/1.1/"><o:meta>' + (f'<dc:title>{title}</dc:title><m:initial-creator>Alice</m:initial-creator>' if title else '')
            + ''.join(f'<m:keyword>{k}</m:keyword>' for k in keywords) + '</o:meta></o:document-meta>')
    return data.getvalue()


def dav_title(user, name):
    body = b'<d:propfind xmlns:d="DAV:" xmlns:nc="http://nextcloud.org/ns"><d:prop><nc:metadata-filemetadata-title/></d:prop></d:propfind>'
    data = request(user, 'PROPFIND', dav(user, name), body, {'Depth': '0', 'Content-Type': 'application/xml'})[1].decode()
    return (re.findall('metadata-filemetadata-title>([^<]+)<', data) or [None])[0]


XMP_OTHER = XMP.replace('Places/Köln', 'Music/Live')
_, odt_id = put(BOB, 'report.odt', odt('Report', 'Work' + RUN, 'Work/Reports'))
_, pdf_id = put(BOB, 'paper.pdf', b'%PDF-1.7\n' + b'x' * 3000000 + XMP_OTHER.replace('Music/Live', 'Papers/Long').encode() + b'\n%%EOF')
_, mp3_id = put(BOB, 'song.mp3', b'ID3 no metadata in here')
put(BOB, 'song.mp3.xmp', XMP_OTHER.encode())
_, txt_id = put(BOB, 'plain.txt', b'nothing')
put(BOB, 'empty.docx', b'')
sync()
check('keywords of a document: top level in Nextcloud', list(tags(odt_id)) == ['Work' + RUN], tags(odt_id))
check('keywords of a document: nested in the app', ids(READER, '/tags/files?path=Work/Reports') == [odt_id])
check('metadata at the end of a large PDF', ids(READER, '/tags/files?path=Papers/Long') == [pdf_id])
check('a sidecar of a file that is not a picture', ids(READER, '/tags/files?path=Music/Live') == [mp3_id] and mp3_id in ids(READER, '/labels/rating/4'))
details = api(READER, 'GET', f'/files/{odt_id}')[1]
check('details of a document', details['details'] == {'title': 'Report', 'creators': ['Alice']} and details['mime'].endswith('opendocument.text'), details)
check('details are available over WebDAV', dav_title(READER, 'report.odt') == 'Report', dav_title(READER, 'report.odt'))
listed = ids(READER, '/files')
check('all files with metadata are listed, and only those', {file_id, odt_id, pdf_id, mp3_id} <= set(listed) and txt_id not in listed, listed)
check('outsiders see no files', ids(EVE, '/files') == [])
put(BOB, 'report.odt', odt('', 'Work/Reports'))
sync()
check('details removed from a file disappear', dav_title(READER, 'report.odt') is None and api(READER, 'GET', f'/files/{odt_id}')[1]['details'] == {})
check('no problems with any of them', api(ALICE, 'GET', '/settings')[1]['status']['errors'] == [], api(ALICE, 'GET', '/settings')[1]['status'])

# ---- background jobs and page
put(BOB, 'c.jpg', jpeg(XMP.replace('Alice', 'Frida')))
for job in ('CrawlJob', 'ProcessQueueJob'):
    listing = json.loads(occ('background-job:list', '--output=json', '--limit=500'))
    occ('background-job:execute', '--force-execute', str(next(j['id'] for j in listing if j['class'].endswith(job))))
check('background jobs sync new photos', 'Frida' in names(READER), names(READER))
status, page, _ = request(READER, 'GET', '/index.php/apps/filemetadata/')
check('the page loads', status == 200 and b'id="filemetadata"' in page, status)
_, s = api(ALICE, 'GET', '/settings')
check('no problems are reported', s['status']['failed'] == 0 and s['status']['queued'] == 0, s)

# ---- favorites
def favorites(user):
    '''Names of the user's favorites, the way Photos finds them'''
    body = f'''<d:searchrequest xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:basicsearch><d:select><d:prop><d:getetag/></d:prop></d:select>
        <d:from><d:scope><d:href>/files/{user}</d:href><d:depth>infinity</d:depth></d:scope></d:from>
        <d:where><d:eq><d:prop><oc:favorite/></d:prop><d:literal>1</d:literal></d:eq></d:where></d:basicsearch></d:searchrequest>'''.encode()
    status, data, _ = request(user, 'SEARCH', '/remote.php/dav/', body, {'Content-Type': 'text/xml'})
    return sorted(h.rsplit('/', 1)[1] for h in re.findall('<d:href>([^<]+)</d:href>', data.decode())) if status == 207 else status


def favorite(user, name, on):
    body = f'<d:propertyupdate xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:set><d:prop><oc:favorite>{on}</oc:favorite></d:prop></d:set></d:propertyupdate>'
    return request(user, 'PROPPATCH', dav(user, name), body.encode(), {'Content-Type': 'text/xml'})[0]


def stars(name, n):
    put(ALICE, name, jpeg(re.sub(r'xmp:Rating="\d"', f'xmp:Rating="{n}"', XMP)))


for name in ('s1.jpg', 's2.jpg', 's3.jpg'):
    stars(name, 5)
favorite(BOB, 's3.jpg', 1)
sync()
check('favorites are not touched until it is turned on', (favorites(BOB), favorites(ALICE)) == (['s3.jpg'], []), (favorites(BOB), favorites(ALICE)))
api(BOB, 'PUT', '/settings', {'folder': '', 'favorites': True})
sync()
check('photos with 5 stars become favorites of a member without a folder', favorites(BOB) == ['s1.jpg', 's2.jpg', 's3.jpg'], favorites(BOB))
check('other members keep their favorites', favorites(ALICE) == [] and favorites(READER) == [])
favorite(BOB, 's1.jpg', 0)
for name in ('s2.jpg', 's3.jpg'):
    stars(name, 3)
sync()
check('fewer stars remove only favorites added by the app, a removed one stays removed', favorites(BOB) == ['s3.jpg'], favorites(BOB))
stars('s2.jpg', 5)
sync()
check('5 stars again make it a favorite again', favorites(BOB) == ['s2.jpg', 's3.jpg'], favorites(BOB))
api(BOB, 'PUT', '/settings', {'folder': '', 'favorites': False})
sync()
check('turning it off keeps only the own favorites', favorites(BOB) == ['s3.jpg'], favorites(BOB))

# ---- Photos app, through Recognize
def photos_key(user, keys={}):
    '''Recognize only answers the Photos app, which gets this key with its page'''
    if user not in keys:
        page = request(user, 'GET', '/index.php/apps/photos/', headers={'Accept': 'text/html'})[1].decode()
        keys[user] = json.loads(base64.b64decode(re.search(r'id="initial-state-photos-recognizeApiKey" value="([^"]+)"', page)[1]))
    return {'X-Recognize-Api-Key': keys[user]}


def persons(user, name=None):
    '''What the Photos app requests: the user's people, or the faces of one'''
    import xml.etree.ElementTree as ET
    path = f'/remote.php/dav/recognize/{user}/faces/' + (urllib.request.quote(name) + '/' if name else '')
    body = b'<d:propfind xmlns:d="DAV:" xmlns:nc="http://nextcloud.org/ns"><d:prop><nc:face-detections/><nc:face-preview-image/><nc:nbItems/></d:prop></d:propfind>'
    status, data, _ = request(user, 'PROPFIND', path, body, {'Depth': '1', 'Content-Type': 'application/xml', **photos_key(user)})
    if status != 207:
        return status
    hrefs = [urllib.request.unquote(h.text).rstrip('/').rsplit('/', 1)[1] for h in ET.fromstring(data).iter('{DAV:}href')]
    return sorted(hrefs[1:])


def photos_app(on):
    return api(ALICE, 'PUT', '/settings', {'folder': FOLDER, 'photosApp': on})[1]


def dav_move(user, source, target):
    base = f'/remote.php/dav/recognize/{user}/faces/'
    return request(user, 'MOVE', base + urllib.request.quote(source), None, {'Destination': URL + base + urllib.request.quote(target), **photos_key(user)})[0]


if '- recognize:' in occ('app:list', '--enabled'):
    expected = names(ALICE)
    check('nothing is in Photos until it is turned on', persons(ALICE) == [], persons(ALICE))
    s = photos_app(True)
    check('Photos can be used', s['photosApp'] and s['photosAppProblem'] == '', s)
    sync()
    seen = parallel(*[lambda u=u: persons(u) for u in (ALICE, BOB, READER, EVE)])
    check('all members see the people in Photos', seen[:3] == [expected] * 3 and len(expected) > 2, (expected, seen))
    check('outsiders see nobody in Photos', seen[3] == [], seen[3])
    before = persons(BOB, 'Dora')
    sync()
    check('another sync does not touch them', len(before) == 1 and persons(BOB, 'Dora') == before, (before, persons(BOB, 'Dora')))

    dav_move(BOB, 'Dora', 'Doris')
    sync()
    check('a rename in Photos is undone', persons(BOB) == expected and len(persons(BOB, 'Dora')) == 1, persons(BOB))
    dora = persons(BOB, 'Dora')[0]
    dav_move(BOB, 'Dora/' + dora, 'Frida/' + dora)
    sync()
    check('a face moved in Photos goes back', persons(BOB) == expected and len(persons(BOB, 'Frida')) == 1, (persons(BOB), persons(BOB, 'Frida')))
    request(BOB, 'DELETE', f'/remote.php/dav/recognize/{BOB}/faces/Alice', headers=photos_key(BOB))
    sync()
    check('a person deleted in Photos comes back', persons(BOB) == expected, persons(BOB))

    occ('config:app:set', 'recognize', 'faces.enabled', '--value=true')
    sync()
    # Web processes cache the server's settings for a few seconds
    for _ in range(10):
        s = api(ALICE, 'GET', '/settings')[1]
        if s['photosAppProblem']:
            break
        time.sleep(1)
    check('it pauses while Recognize looks for faces itself', persons(BOB) == [] and s['photosAppProblem'] == 'recognition-on', (persons(BOB), s))
    occ('config:app:set', 'recognize', 'faces.enabled', '--value=false')
    sync()
    check('and resumes afterwards', persons(BOB) == names(BOB), persons(BOB))
    photos_app(False)
    sync()
    check('turning it off removes the people from Photos', persons(BOB) == [] and names(BOB) != [], persons(BOB))
else:
    print('skip  Photos app, Recognize is not enabled')

check('the photos are still identical', file_hashes() == originals)
print(f'\n{failed} failed' if failed else '\nall passed')
sys.exit(bool(failed))
