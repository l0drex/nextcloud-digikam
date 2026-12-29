#!/usr/bin/env python3
"""End-to-end test against a throwaway Nextcloud with the groupfolders app.

If the Recognize app is enabled, the Photos app integration is tested too.

Usage: run.py URL ADMIN_PASSWORD SHELL_COMMAND...
SHELL_COMMAND opens a shell as the web server user in the Nextcloud directory, e.g.
podman exec -i -u www-data nextcloud sh
Never point this at a real server: it creates users, tags and files.
"""
import base64, hashlib, http.cookiejar, json, re, shlex, struct, subprocess, sys, time, urllib.error, urllib.request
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
    status, data, _ = request(user, method, '/index.php/apps/prophoto/api' + path, body)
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


def tags(file_id=None):
    """name => id of all tags assigned to the file, or of all tags there are"""
    body = b'<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:id/><oc:display-name/></d:prop></d:propfind>'
    import xml.etree.ElementTree as ET
    _, data, _ = request(ALICE, 'PROPFIND', f'/remote.php/dav/systemtags-relations/files/{file_id}' if file_id else '/remote.php/dav/systemtags/', body, {'Depth': '1', 'Content-Type': 'application/xml'})
    ns = '{http://owncloud.org/ns}'
    return {n.text: r.find(f'.//{ns}id').text for r in ET.fromstring(data) if (n := r.find(f'.//{ns}display-name')) is not None and n.text}


def sync():
    return occ('prophoto:sync', ALICE)


def photos(user, path):
    return [p['id'] for p in api(user, 'GET', path)[1]]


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
check('a tag includes the photos of tags below it', all(photos(READER, '/tags/photos?path=' + urllib.request.quote(p)) == [file_id] for p in ('Places', 'Places/Köln')))
check('outsiders see no tags', api(EVE, 'GET', '/tags')[1] == [] and photos(EVE, '/tags/photos?path=Places') == [])
check('photos by label', photos(BOB, '/labels/rating/4') == [file_id])
check('outsiders see no labels', api(EVE, 'GET', '/labels')[1] == {'rating': {}, 'color': {}, 'pick': {}} and photos(EVE, '/labels/rating/4') == [])
check('outsiders see nothing', seen[3] == [], seen)
check('outsiders cannot open the photo', api(EVE, 'GET', f'/photos/{file_id}')[0] == 404)
check('the photo is unchanged', get(ALICE, 'a.jpg').encode() == photo.decode('utf-8', 'replace').encode())

# ---- a change made in digiKam (same byte length, so the JPEG stays valid)
put(BOB, 'a.jpg', photo.replace('Places/Köln'.encode(), 'Places/Essen'.encode()).replace(b'Winter', b'Sommer'))
sync()
t2 = tags(file_id)
check('a tag changed in digiKam is replaced', 'Sommer' in t2 and 'Winter' not in t2 and len(t2) == 2, t2)
check('and also in the app', photos(READER, '/tags/photos?path=Places/Essen') == [file_id] and photos(READER, '/tags/photos?path=' + urllib.request.quote('Places/Köln')) == [])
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
      and api(BOB, 'PUT', f'/photos/{file_id}/labels/rating', {'value': 1})[0] in (404, 405))

# A nested tag that someone adds by hand, although the photo has it in digiKam too
_, _, h = request(BOB, 'POST', '/remote.php/dav/systemtags/', {'name': 'Places/Essen', 'userVisible': True, 'userAssignable': True})
nested_id = h['Content-Location'].rsplit('/', 1)[1] if 'Content-Location' in h else tags()['Places/Essen']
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
check('later they move to the people', 'People/' + EMIL not in app_tags() and tagged_id in photos(READER, '/people/photos?name=' + EMIL), app_tags())
# ---- all images
for path in ('Trip', 'Trip/Day 10', 'Trip/Day 2'):
    request(BOB, 'MKCOL', dav(BOB, urllib.request.quote(path)))
SUB = {n: put(BOB, urllib.request.quote(n), SCAN)[1] for n in ('Trip/Day 10/x.jpg',)}
for n in ('Trip/Day 2/p10.jpg', 'Trip/Day 2/p9.jpg'):
    # Without a date inside, that of the file counts
    SUB[n] = int(request(BOB, 'PUT', dav(BOB, urllib.request.quote(n)), SCAN, {'Content-Type': 'image/jpeg', 'X-OC-MTime': '1500000000'})[2]['OC-FileId'][:8])
def dated(date):
    return SCAN[:2] + b'\xff\xe1' + struct.pack('>H', 78) + b'Exif\0\0MM\0\x2a' + struct.pack('>IHHHIII', 8, 1, 0x8769, 4, 1, 26, 0) + struct.pack('>HHHIII', 1, 0x9003, 2, 20, 44, 0) + date.encode() + b'\0\0\0\0\0\0\0' + SCAN[2:]


# The date inside the photo counts, not that of the file. Their names sort the other way round.
SUB['Trip/Day 2/new.jpg'] = put(BOB, urllib.request.quote('Trip/Day 2/new.jpg'), dated('2021:06:01 10:00:00'))[1]
request(BOB, 'MKCOL', dav(BOB, 'Trip/Day%201'))
request(BOB, 'PUT', dav(BOB, 'Trip/Day%201/old.jpg'), dated('2020:06:01 10:00:00'), {'Content-Type': 'image/jpeg'})
request(BOB, 'MKCOL', dav(BOB, 'Trip/Day%203'))
request(BOB, 'PUT', dav(BOB, 'Trip/Day%203/newest.jpg'), dated('2022:06:01 10:00:00'), {'Content-Type': 'image/jpeg'})
put(BOB, 'Trip/notes.txt', b'no image')
sync()
folders = {f['path']: [p['id'] for p in f['photos']] for f in api(READER, 'GET', '/images')[1]}
check('images are grouped by the folder they are in, the earliest first', folders.get(FOLDER + '/Trip/Day 2') == [SUB['Trip/Day 2/p9.jpg'], SUB['Trip/Day 2/p10.jpg'], SUB['Trip/Day 2/new.jpg']] and file_id in folders[FOLDER], folders)
check('folders with the latest images come first, those without images are left out', sorted(list(folders)[:2]) == [FOLDER, FOLDER + '/Trip/Day 10'] and list(folders)[2:] == [FOLDER + f'/Trip/Day {n}' for n in (3, 2, 1)], list(folders))
check('outsiders see no images', api(EVE, 'GET', '/images')[1] == [])

# ---- thumbnails inside the photos
def thumbnail(user, file_id):
    status, data, headers = request(user, 'GET', f'/index.php/apps/prophoto/api/photos/{file_id}/thumbnail', headers={'Accept': '*/*'})
    return status, data


tiff = b'II*\0' + struct.pack('<IHHHIIHHIII', 8, 2, 0x0201, 4, 1, 38, 0x0202, 4, 1, len(SCAN), 0) + SCAN
exif = b'Exif\0\0' + tiff
_, with_thumbnail = put(BOB, 'thumbnail.jpg', SCAN[:2] + b'\xff\xe1' + struct.pack('>H', len(exif) + 2) + exif + SCAN[2:])
_, raw = put(BOB, 'thumbnail.ARW', tiff)
check('the thumbnail inside a photo', thumbnail(READER, with_thumbnail) == (200, SCAN), thumbnail(READER, with_thumbnail))
check('the thumbnail inside a RAW file', thumbnail(READER, raw) == (200, SCAN), thumbnail(READER, raw))
check('a photo without a thumbnail', thumbnail(READER, file_id) == (204, b''), thumbnail(READER, file_id))
check('outsiders cannot see thumbnails', thumbnail(EVE, with_thumbnail)[0] == 404)

# ---- files with the same name
request(BOB, 'MKCOL', dav(BOB, 'Pairs'))
PAIR = {n: put(BOB, 'Pairs/' + n, data)[1] for n, data in (
    ('x1.ARW', b'II*\0 no real raw file'), ('X1.jpg', jpeg(XMP)), ('x1.png', dated('2030:01:01 00:00:00')), ('x1.txt', b'x'), ('x10.ARW', b'II*\0'), ('x2.jpg', dated('2019:06:01 10:00:00')))}
put(BOB, 'x1.jpg', SCAN)
sync()
pairs = next(f['photos'] for f in api(READER, 'GET', '/images')[1] if f['path'] == FOLDER + '/Pairs')
check('files with the same name are one photo, the JPEG is shown', {p['id']: p['count'] for p in pairs} == {PAIR['X1.jpg']: 3, PAIR['x10.ARW']: 1, PAIR['x2.jpg']: 1} and pairs[0]['id'] == PAIR['x2.jpg'], (pairs, PAIR))
check('photos have a date', all(isinstance(p['date'], int) and p['date'] > 0 for p in pairs), pairs)
group = api(READER, 'GET', f"/photos/{PAIR['x1.ARW']}")[1]['group']
check('a photo knows the others with its name, RAW comes last', [g['id'] for g in group] == [PAIR['X1.jpg'], PAIR['x1.png'], PAIR['x1.ARW']], group)
make = XMP.replace('xmp:Rating=', 'xmp:CreateDate="2023-05-06T07:08:09+02:00" xmlns:tiff="http://ns.adobe.com/tiff/1.0/" xmlns:aux="http://ns.adobe.com/exif/1.0/aux/" tiff:Make="Canon" tiff:Model="Canon EOS 5D" aux:Lens="EF50mm" xmp:Rating=')
_, camera_id = put(BOB, 'camera.jpg', jpeg(make))
sync()
details = api(READER, 'GET', f'/photos/{camera_id}')[1]
check('date, camera, lens and faces of a photo', (details['taken'], details['camera'], details['lens'], [f['name'] for f in details['faces']]) == (1683356889, 'Canon EOS 5D', 'EF50mm', ['Alice', 'Bob']), details)
check('a file without them', api(READER, 'GET', f"/photos/{PAIR['x1.ARW']}")[1].items() >= {'camera': None, 'lens': None, 'taken': None}.items())
check('a photo without others is alone', len(api(READER, 'GET', f"/photos/{PAIR['x2.jpg']}")[1]['group']) == 1)

# ---- background jobs and page
put(BOB, 'c.jpg', jpeg(XMP.replace('Alice', 'Frida')))
for job in ('CrawlJob', 'ProcessQueueJob'):
    listing = json.loads(occ('background-job:list', '--output=json', '--limit=500'))
    occ('background-job:execute', '--force-execute', str(next(j['id'] for j in listing if j['class'].endswith(job))))
check('background jobs sync new photos', 'Frida' in names(READER), names(READER))
status, page, _ = request(READER, 'GET', '/index.php/apps/prophoto/')
check('the page loads', status == 200 and b'id="prophoto"' in page, status)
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

# ---- contacts
def picture(red, green, blue):
    """JPEG of one color"""
    SHELL.stdin.write(f"php -r '$i=imagecreatetruecolor(400,300);imagefill($i,0,0,{red << 16 | green << 8 | blue});ob_start();imagejpeg($i);echo base64_encode(ob_get_clean());'; echo\n")
    SHELL.stdin.flush()
    return base64.b64decode(SHELL.stdout.readline())


def color(jpeg_data):
    """'red', 'green' or 'blue', whatever a JPEG has most of, with its size"""
    SHELL.stdin.write(f"php -r '$i=imagecreatefromstring(base64_decode(\"{base64.b64encode(jpeg_data).decode()}\"));$c=imagecolorat($i,1,1);$c=[\"red\"=>$c>>16&255,\"green\"=>$c>>8&255,\"blue\"=>$c&255];echo array_search(max($c),$c),\" \",imagesx($i),\"x\",imagesy($i);'; echo\n")
    SHELL.stdin.flush()
    return SHELL.stdout.readline().strip()


def card(user, uid, method='GET', text=None, query=''):
    path = f'/remote.php/dav/addressbooks/users/{user}/contacts/{uid}.vcf{query}'
    status, data, headers = request(user, method, path, text and text.encode(), {'Content-Type': 'text/vcard', 'Accept': '*/*'})
    return data if method == 'GET' and status == 200 else status


def vcard(uid, name, version='3.0', more=''):
    return f'BEGIN:VCARD\r\nVERSION:{version}\r\nUID:{uid}\r\nFN:{name}\r\nN:{name};;;;\r\nTEL:+49 1\r\n{more}END:VCARD\r\n'


def contact_photo(user, uid):
    data = card(user, uid, query='?photo')
    return color(data) if isinstance(data, bytes) and data else None


def contact_photos(user, *uids):
    return [contact_photo(user, uid) for uid in uids]


def person_path(name, sub=''):
    return f'/people/contact{sub}?name=' + urllib.request.quote(name)


GINA, HUGO, IDA, JAN = (n + RUN for n in ('Gina', 'Hugo', 'Ida', 'Jan'))
def with_xmp(image, name):
    payload = b'http://ns.adobe.com/xap/1.0/\0' + XMP.replace('Alice', name).encode()
    return image[:2] + b'\xff\xe1' + struct.pack('>H', len(payload) + 2) + payload + image[2:]


# Uploaded in another order than they were taken in, which the Photos app reads from the name
RED, GREEN, BLUE = picture(220, 0, 0), picture(0, 220, 0), picture(0, 0, 220)
for person in (GINA, HUGO, IDA, JAN):
    for name, image in (('IMG_20200101_120000', RED), ('IMG_20240101_120000', GREEN), ('IMG_20220101_120000', BLUE)):
        put(ALICE, f'{name}_{person}.jpg', with_xmp(image, person))
own = 'PHOTO;ENCODING=b;TYPE=JPEG:' + base64.b64encode(BLUE).decode() + '\r\n'
api(BOB, 'GET', '/contacts')
request(BOB, 'PROPFIND', f'/remote.php/dav/addressbooks/users/{BOB}/', b'', {'Depth': '1'})
created = [card(BOB, uid, 'PUT', text) for uid, text in {
    'g3': vcard('g3', 'Gina Long'), 'g4': vcard('g4', 'Gina Four', '4.0'), 'hugo': vcard('hugo', HUGO.upper()),
    'ida': vcard('ida', IDA, more=own), 'j1': vcard('j1', JAN), 'j2': vcard('j2', JAN)}.items()]
check('contacts are created', created == [201] * 6, created)
sync()
faces = api(BOB, 'GET', '/people/faces?name=' + GINA)[1]
check('faces of a person', len(faces) == 3 and all(f['name'] == GINA and f['w'] > 0 for f in faces), faces)
check('outsiders see no faces', api(EVE, 'GET', '/people/faces?name=' + GINA)[1] == [])
check('contacts are not touched until it is turned on', contact_photos(BOB, 'g3', 'hugo', 'j1') == [None] * 3 and api(BOB, 'GET', person_path(HUGO))[1] == {'contact': None})
found = api(BOB, 'GET', '/contacts?search=gina')[1]
check('contacts are found by a part of the name', [c['name'] for c in found] == ['Gina Four', 'Gina Long'], found)
check('everyone only finds their own contacts', api(ALICE, 'GET', '/contacts?search=gina')[1] == [], api(ALICE, 'GET', '/contacts?search=gina'))
g4, g3 = found
link = lambda user, name, c: api(user, 'PUT', '/people/contact', {'name': name, 'book': c['book'], 'uid': c['uid']})
check('contacts of others cannot be linked', link(ALICE, GINA, g3)[0] == 404 and link(EVE, GINA, g3)[0] == 404)
check('unknown people cannot be linked', link(BOB, 'Nobody', g3)[0] == 404)
for version, c in (('3.0', g3), ('4.0', g4)):
    status, body = link(BOB, GINA, c)
    check(f'a linked contact gets the latest face (vCard {version})', status == 200 and body['contact']['photo'] and contact_photo(BOB, c['uid']).startswith('green'), (status, body, contact_photo(BOB, c['uid'])))
    status, body = api(BOB, 'PUT', '/people/contact/photo', {'name': GINA, 'faceId': faces[2]['id']})
    text = card(BOB, c['uid']).decode()
    check(f'another face can be chosen (vCard {version})', status == 200 and contact_photo(BOB, c['uid']).startswith('red') and text.count('PHOTO') == 1 and 'TEL:+49 1' in text, (status, body, contact_photo(BOB, c['uid']), text[:300]))
check('the photo is square', len(set(contact_photo(BOB, 'g3').split()[1].split('x'))) == 1, contact_photo(BOB, 'g3'))
check('version 3 photos have the parameters that phones need', 'PHOTO;ENCODING=B;TYPE=JPEG:' in card(BOB, 'g3').decode().upper(), card(BOB, 'g3')[:300])
check('faces of other people cannot be chosen', api(BOB, 'PUT', '/people/contact/photo', {'name': GINA, 'faceId': api(BOB, 'GET', '/people/faces?name=' + HUGO)[1][0]['id']})[0] == 404)
check('other members have their own links', api(ALICE, 'GET', person_path(GINA))[1] == {'contact': None})
api(BOB, 'PUT', '/settings', {'folder': '', 'contacts': True})
sync()
check('contacts with the same name are linked', (api(BOB, 'GET', person_path(HUGO))[1]['contact'] or {}).get('uid') == 'hugo' and contact_photo(BOB, 'hugo').startswith('green'), (api(BOB, 'GET', person_path(HUGO)), contact_photo(BOB, 'hugo')))
check('a photo that a contact already has stays', (api(BOB, 'GET', person_path(IDA))[1]['contact'] or {}).get('uid') == 'ida' and contact_photo(BOB, 'ida') == 'blue 400x300', contact_photo(BOB, 'ida'))
check('it does not guess between contacts with the same name', api(BOB, 'GET', person_path(JAN))[1] == {'contact': None} and contact_photos(BOB, 'j1', 'j2') == [None, None])
check('an own link and a chosen photo stay', api(BOB, 'GET', person_path(GINA))[1]['contact']['uid'] == 'g4' and contact_photo(BOB, 'g4').startswith('red'))
card(BOB, 'hugo', 'PUT', vcard('hugo', HUGO))
sync()
check('a photo removed from a contact does not come back', contact_photo(BOB, 'hugo') is None, contact_photo(BOB, 'hugo'))
api(BOB, 'DELETE', person_path(HUGO))
sync()
check('a removed link does not come back', api(BOB, 'GET', person_path(HUGO))[1] == {'contact': None}, api(BOB, 'GET', person_path(HUGO)))
api(BOB, 'PUT', '/settings', {'folder': '', 'contacts': False})
for person in (GINA, HUGO, IDA, JAN):
    for name in ('IMG_20200101_120000', 'IMG_20240101_120000', 'IMG_20220101_120000'):
        request(ALICE, 'DELETE', dav(ALICE, f'{name}_{person}.jpg'))
sync()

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
