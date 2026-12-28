#!/usr/bin/env python3
"""End-to-end test against a throwaway Nextcloud with the groupfolders app.

If the Recognize app is enabled, the Photos app integration is tested too.

Usage: run.py URL ADMIN_PASSWORD SHELL_COMMAND...
SHELL_COMMAND opens a shell as the web server user in the Nextcloud directory, e.g.
podman exec -i -u www-data nextcloud sh
Never point this at a real server: it creates users, tags and files.
"""
import base64, http.cookiejar, json, re, shlex, struct, subprocess, sys, time, urllib.error, urllib.request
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
    status, data, _ = request(user, method, '/index.php/apps/digikamsync/api' + path, body)
    return status, json.loads(data or b'null') if data[:1] in b'[{n' else data[:200]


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
    return occ('digikamsync:sync', ALICE)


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

long_tag = 'Places/' + 'Very long level/' * 6 + 'Ende'
photo = jpeg(XMP.replace('<rdf:li>Places/Köln</rdf:li>', f'<rdf:li>Places/Köln</rdf:li><rdf:li>{long_tag}</rdf:li>'))
status, file_id = put(ALICE, 'a.jpg', photo)
check('upload into the group folder', status in (201, 204) and file_id > 0, status)

# ---- reading
status, body = api(ALICE, 'PUT', '/settings', {'folder': '/nope', 'writeBack': False})
check('unknown folder is rejected', status == 400, (status, body))
status, body = api(ALICE, 'PUT', '/settings', {'folder': FOLDER, 'writeBack': False})
check('one member chooses the group folder', status == 200, (status, body))
out = sync()
t = tags(file_id)
check('only custom tags become Nextcloud tags', len(t) == 2 and 'Places/Köln' in t, (out, t))
check('a long tag gets a short name', any(n.startswith('…') and n[:-8].endswith('Ende') for n in t), t)
seen = parallel(*[lambda u=u: names(u) for u in (ALICE, BOB, READER, EVE)])
check('the member sees the people', seen[0] == ['Alice', 'Bob'], seen)
check('other members see them without any setup', seen[1] == ['Alice', 'Bob'], seen)
check('read-only members see them', seen[2] == ['Alice', 'Bob'], seen)
for user in (ALICE, READER):
    check('labels are shown in the app', api(user, 'GET', '/labels')[1] == {'rating': {'4': 1}, 'color': {'2': 1}, 'pick': {'3': 1}}, api(user, 'GET', '/labels'))
check('photos by label', api(BOB, 'GET', '/labels/rating/4')[1] == [file_id])
check('outsiders see no labels', api(EVE, 'GET', '/labels')[1] == {'rating': {}, 'color': {}, 'pick': {}} and api(EVE, 'GET', '/labels/rating/4')[1] == [])
check('outsiders see nothing', seen[3] == [], seen)
check('outsiders cannot open the photo', api(EVE, 'GET', f'/photos/{file_id}')[0] == 404)
check('one-way sync left the photo alone', get(ALICE, 'a.jpg').encode() == photo.decode('utf-8', 'replace').encode())
check('no editing while write-back is off', api(BOB, 'POST', '/people/rename', {'name': 'Bob', 'newName': 'X'})[0] == 403)

# ---- a change made in digiKam (same byte length, so the JPEG stays valid)
put(BOB, 'a.jpg', photo.replace('Places/Köln'.encode(), 'Places/Essen'.encode()))
sync()
t2 = tags(file_id)
check('a tag changed in digiKam is replaced', 'Places/Essen' in t2 and 'Places/Köln' not in t2 and len(t2) == 2, t2)
sync()
check('a second sync changes nothing', tags(file_id) == t2, tags(file_id))

# ---- writing back
status, _ = api(ALICE, 'PUT', '/settings', {'folder': FOLDER, 'writeBack': True})
sync()
check('turning write-back on removes nothing', tags(file_id) == t2, tags(file_id))
rel = f'/remote.php/dav/systemtags-relations/files/{file_id}/'
request(BOB, 'DELETE', rel + t2['Places/Essen'])
_, _, h = request(BOB, 'POST', '/remote.php/dav/systemtags/', {'name': 'New ' + RUN, 'userVisible': True, 'userAssignable': True})
request(BOB, 'PUT', rel + h['Content-Location'].rsplit('/', 1)[1])
out = sync()
text = get(ALICE, 'a.jpg')
check('tags changed by another member reach the photo', 'New ' + RUN in text and 'Places/Essen' not in text, out)
check('the long tag is intact in the photo', long_tag in text)
check('the image data is intact', get(ALICE, 'a.jpg').endswith(SCAN[20:].decode('utf-8', 'replace')))

check('read-only members cannot rename', api(READER, 'POST', '/people/rename', {'name': 'Bob', 'newName': 'X'})[0] == 403)
check('names with a slash are rejected', api(BOB, 'POST', '/people/rename', {'name': 'Bob', 'newName': 'a/b'})[0] == 400)
status, body = api(BOB, 'POST', '/people/rename', {'name': 'Bob', 'newName': 'Robert'})
check('a member renames a person', status == 200 and names(ALICE) == ['Alice', 'Robert'], (status, body, names(ALICE)))
sync()
text = get(ALICE, 'a.jpg')
check('the new name is in the photo', 'People/Robert' in text and 'Bob' not in text, text[:3000])
check('people do not become Nextcloud tags', not any(n.startswith('People/') for n in tags(file_id)), tags(file_id))

_, p = api(BOB, 'GET', f'/photos/{file_id}')
face = next(f for f in p['faces'] if f['name'] == 'Robert')
check('outsiders cannot remove a face', api(EVE, 'DELETE', f'/photos/{file_id}/faces/{face["id"]}')[0] == 403)
check('a member removes a face', api(BOB, 'DELETE', f'/photos/{file_id}/faces/{face["id"]}')[0] == 200)
sync()
check('the face is gone everywhere', 'Robert' not in get(ALICE, 'a.jpg') and names(READER) == ['Alice'], names(READER))

check('read-only members cannot rate', api(READER, 'PUT', f'/photos/{file_id}/labels/rating', {'value': 1})[0] == 403)
check('unknown labels are rejected', api(BOB, 'PUT', f'/photos/{file_id}/labels/rating', {'value': 6})[0] == 400)
api(BOB, 'PUT', f'/photos/{file_id}/labels/color', {'value': 0})
_, p = api(BOB, 'PUT', f'/photos/{file_id}/labels/rating', {'value': 5})
check('a member changes labels', p['labels'] == {'rating': 5, 'pick': 3}, p)
sync()
text = get(ALICE, 'a.jpg')
check('the labels are in the photo', 'Rating="5"' in text and 'ColorLabel="0"' in text and api(READER, 'GET', '/labels')[1] == {'rating': {'5': 1}, 'color': {}, 'pick': {'3': 1}}, text[:900])

# A person who is only tagged. The photo is synced before the app knows that this is a person.
_, tagged_id = put(ALICE, '0.jpg', jpeg(XMP.replace('mwg-rs:Type="Face"', 'mwg-rs:Type="x"').replace('<mwg-rs:Type>Face', '<mwg-rs:Type>x').replace('Alice', 'Emil').replace('MP:RegionInfo', 'MP:Nothing')))
sync()
check('unknown people are ordinary tags at first', 'People/Emil' in tags(tagged_id), tags(tagged_id))
put(ALICE, 'e.jpg', jpeg(XMP.replace('Alice', 'Emil')))
sync()
check('later they move to the people', 'People/Emil' not in tags(tagged_id) and tagged_id in api(READER, 'GET', '/people/photos?name=Emil')[1], tags(tagged_id))
api(BOB, 'POST', '/people/rename', {'name': 'Emil', 'newName': 'Emilia'})
sync()
check('people without a face can be renamed', 'People/Emilia' in get(ALICE, '0.jpg') and 'People/Emil<' not in get(ALICE, '0.jpg') and 'Emil' not in names(BOB), names(BOB))

occ('tag:delete', tags(file_id)['New ' + RUN])
put(ALICE, 'a.jpg', request(ALICE, 'GET', dav(ALICE, 'a.jpg'))[1])
sync()
check('deleting a whole tag does not empty photos', 'New ' + RUN in get(ALICE, 'a.jpg') and 'New ' + RUN in tags(file_id), tags(file_id))

# ---- background jobs and page
put(BOB, 'b.jpg', jpeg(XMP.replace('Alice', 'Dora')))
for job in ('CrawlJob', 'ProcessQueueJob'):
    listing = json.loads(occ('background-job:list', '--output=json', '--limit=500'))
    occ('background-job:execute', '--force-execute', str(next(j['id'] for j in listing if j['class'].endswith(job))))
check('background jobs sync new photos', 'Dora' in names(READER), names(READER))
status, page, _ = request(READER, 'GET', '/index.php/apps/digikamsync/')
check('the page loads', status == 200 and b'id="digikamsync"' in page, status)
_, s = api(ALICE, 'GET', '/settings')
check('no problems are reported', s['status']['failed'] == 0 and s['status']['queued'] == 0, s)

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
    return api(ALICE, 'PUT', '/settings', {'folder': FOLDER, 'writeBack': True, 'photosApp': on})[1]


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

    status = dav_move(BOB, 'Dora', 'Doris')
    sync()
    check('a rename in Photos reaches the photo', 'People/Doris' in get(ALICE, 'b.jpg') and 'Dora' not in get(ALICE, 'b.jpg'), status)
    check('and all other members', 'Doris' in persons(READER) and 'Dora' not in persons(READER) and names(ALICE) == persons(ALICE), persons(READER))
    status = dav_move(READER, 'Doris', 'Nope')
    sync()
    check('read-only members cannot rename in Photos', 'People/Doris' in get(ALICE, 'b.jpg') and 'Doris' in persons(READER) and 'Nope' not in persons(READER), (status, persons(READER)))
    status = dav_move(BOB, 'Doris/' + persons(BOB, 'Doris')[0], 'Alice/' + persons(BOB, 'Doris')[0])
    sync()
    check('a face moved in Photos gets the other name', 'Doris' not in names(ALICE) and len(persons(ALICE, 'Alice')) == 2 and 'People/Doris' not in get(ALICE, 'b.jpg'), (status, names(ALICE)))
    request(BOB, 'DELETE', f'/remote.php/dav/recognize/{BOB}/faces/Alice', headers=photos_key(BOB))
    sync()
    check('deleting a person in Photos does not empty photos', 'People/Alice' in get(ALICE, 'b.jpg') and len(persons(BOB, 'Alice')) == 2, persons(BOB))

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

print(f'\n{failed} failed' if failed else '\nall passed')
sys.exit(bool(failed))
