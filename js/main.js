(function () {
	'use strict'

	const root = () => document.getElementById('digikamsync')
	const base = OC.generateUrl('/apps/digikamsync/api')

	async function api(method, path, body) {
		const response = await fetch(base + path, {
			method,
			headers: { requesttoken: OC.requestToken, 'Content-Type': 'application/json', Accept: 'application/json' },
			body: body === undefined ? undefined : JSON.stringify(body),
		})
		const data = await response.json().catch(() => ({}))
		if (!response.ok) {
			throw new Error(data.message || 'The server could not complete this request.')
		}
		return data
	}

	/** Builds an element. Text is always set as text, never as HTML. */
	function el(tag, props = {}, ...children) {
		const node = document.createElement(tag)
		for (const [key, value] of Object.entries(props)) {
			if (key.startsWith('on')) {
				node.addEventListener(key.slice(2), value)
			} else if (key === 'style') {
				Object.assign(node.style, value)
			} else if (key in node) {
				node[key] = value
			} else {
				node.setAttribute(key, value)
			}
		}
		node.append(...children.filter((child) => child !== null))
		return node
	}

	/** Opens a dialog that closes with Escape or a click next to it, and then goes away */
	function openPopup(dialog) {
		dialog.addEventListener('click', (event) => event.target === dialog && dialog.close())
		// Browsers do this on their own, unless a script of the page handles the key first
		dialog.addEventListener('keydown', (event) => event.key === 'Escape' && dialog.close())
		dialog.addEventListener('close', () => dialog.remove())
		document.body.append(dialog)
		dialog.showModal()
	}

	const preview = (fileId, size) => OC.generateUrl('/core/preview') + `?fileId=${fileId}&x=${size}&y=${size}&a=1`
	const displayName = (name) => name || 'Unnamed'

	/** digiKam's labels, the index is the value stored in the photo */
	const LABELS = {
		rating: { title: 'Rating', values: [null, '★', '★★', '★★★', '★★★★', '★★★★★'] },
		color: { title: 'Color label', values: [null, 'Red', 'Orange', 'Yellow', 'Green', 'Blue', 'Magenta', 'Gray', 'Black', 'White'] },
		pick: { title: 'Pick label', values: [null, 'Rejected', 'Pending', 'Accepted'] },
	}
	const COLORS = [null, '#e33', '#f80', '#fc0', '#3a3', '#36d', '#c3c', '#888', '#000', '#fff']
	const plural = (count) => count === 1 ? '1 photo' : `${count} photos`

	/** Shows only the face, by scaling and shifting the whole preview inside a square */
	function faceCrop(face) {
		const box = el('span', { className: 'dks-crop' })
		const image = el('img', { alt: '', loading: 'lazy' })
		image.addEventListener('load', () => {
			const ratio = image.naturalWidth / image.naturalHeight
			// Tagged without a face region: show the whole photo
			face = face.w > 0 ? face : { x: 0, y: 0, w: 1, h: 1 }
			// Side of the visible square, as a share of the image width
			const side = Math.min(Math.max(face.w, face.h / ratio) * 1.5, 1, 1 / ratio)
			const clamp = (value, max) => Math.min(Math.max(value, 0), Math.max(max, 0))
			const left = clamp(face.x + face.w / 2 - side / 2, 1 - side)
			const top = clamp((face.y + face.h / 2) / ratio - side / 2, 1 / ratio - side)
			Object.assign(image.style, {
				width: `${100 / side}%`,
				left: `${-100 * left / side}%`,
				top: `${-100 * top / side}%`,
				visibility: 'visible',
			})
		})
		image.src = preview(face.fileId, 1024)
		box.append(image)
		return box
	}

	function show(...children) {
		root().replaceChildren(
			el('button', { className: 'dks-toggle', 'aria-controls': 'dks-nav', 'aria-expanded': 'false', onclick: () => toggleSidebar() }, 'Menu'),
			...children,
		)
	}

	function message(text, isError = false) {
		return el('p', { className: isError ? 'dks-error' : 'dks-hint', role: isError ? 'alert' : 'status' }, text)
	}

	// ---- views

	function photoGrid(ids) {
		return ids.length === 0 ? message('No photos.') : el('ul', { className: 'dks-grid' }, ...ids.map((id) => el('li', {},
			el('button', { className: 'dks-photo', 'aria-label': 'Open photo', onclick: () => photoView(id) },
				el('img', { src: preview(id, 512), alt: '', loading: 'lazy' })))))
	}

	// ---- sidebar

	function navEntry(hash, count, ...label) {
		return el('li', {}, el('a', { href: '#' + hash }, el('span', {}, ...label), el('span', { className: 'dks-count' }, String(count))))
	}

	function navSection(kind, counts) {
		const { title, values } = LABELS[kind]
		// Best rating first
		const used = Object.keys(counts).map(Number).sort((a, b) => kind === 'rating' ? b - a : a - b)
		return used.length === 0 ? [] : [el('h2', {}, title), el('ul', {}, ...used.map((value) => navEntry(`label/${kind}/${value}`, counts[value],
			kind === 'color' ? el('span', { className: 'dks-swatch', style: { background: COLORS[value] } }) : null,
			values[value])))]
	}

	/** @returns {Promise<Array>} the people, which the start page shows too */
	async function loadSidebar() {
		const [people, labels] = await Promise.all([api('GET', '/people'), api('GET', '/labels')])
		document.getElementById('dks-nav').replaceChildren(
			el('div', { className: 'dks-nav-list' },
				el('ul', {}, navEntry('', people.length, 'People')),
				...Object.keys(LABELS).flatMap((kind) => navSection(kind, labels[kind]))),
			el('button', { onclick: settingsDialog }, 'Settings'),
		)
		return people
	}

	function markCurrent() {
		const hash = location.hash.startsWith('#label/') ? location.hash : '#'
		for (const link of document.querySelectorAll('#dks-nav a')) {
			link.getAttribute('href') === hash ? link.setAttribute('aria-current', 'page') : link.removeAttribute('aria-current')
		}
	}

	function toggleSidebar(open) {
		document.getElementById('dks-nav').classList.toggle('dks-open', open)
		document.querySelector('.dks-toggle')?.setAttribute('aria-expanded', document.getElementById('dks-nav').classList.contains('dks-open'))
	}

	// ---- pages

	async function peopleView() {
		const people = await loadSidebar()
		show(el('h2', {}, 'People'), people.length === 0
			? message('No people yet. Choose your photo folder in the settings, or ask the person who manages the shared folder to do so. New photos appear after the next background job.')
			: el('ul', { className: 'dks-grid' }, ...people.map((person) => el('li', {},
				el('a', { href: '#person/' + encodeURIComponent(person.name) },
					faceCrop(person.cover),
					el('strong', {}, displayName(person.name)),
					el('span', {}, plural(person.count)))))))
	}

	async function labelView(kind, value) {
		const ids = await api('GET', `/labels/${kind}/${value}`)
		show(
			el('h2', {}, `${LABELS[kind].title}: ${LABELS[kind].values[value]}`),
			photoGrid(ids),
		)
	}

	async function personView(name) {
		const ids = await api('GET', '/people/photos?name=' + encodeURIComponent(name))
		show(
			el('div', { className: 'dks-row' },
				el('a', { className: 'button', href: '#' }, 'Back'),
				el('h2', {}, displayName(name))),
			photoGrid(ids),
		)
	}

	async function photoView(fileId) {
		const dialog = el('dialog', { className: 'dks-viewer' })
		const close = el('button', { onclick: () => dialog.close() }, 'Close')
		try {
			const photo = await api('GET', '/photos/' + fileId)
			const labels = Object.entries(LABELS)
				.filter(([kind]) => photo.labels[kind])
				.map(([kind, { title, values }]) => el('span', {}, `${title}: ${values[photo.labels[kind]]}`))
			dialog.append(
				el('div', { className: 'dks-row' },
					el('h3', {}, photo.name),
					el('a', { className: 'button', href: OC.generateUrl('/f/' + fileId) }, 'Show in Files'),
					close),
				el('div', { className: 'dks-stage' },
					el('img', { src: preview(fileId, 2048), alt: photo.name }),
					...photo.faces.filter((face) => face.w > 0).map((face) => el('span', {
						className: 'dks-box',
						title: displayName(face.name),
						style: { left: face.x * 100 + '%', top: face.y * 100 + '%', width: face.w * 100 + '%', height: face.h * 100 + '%' },
					}, el('span', {}, displayName(face.name))))),
				el('div', { className: 'dks-row dks-labels' }, ...labels),
				el('ul', { className: 'dks-row dks-faces' }, ...photo.faces.map((face) => el('li', {},
					el('a', { className: 'button', href: '#person/' + encodeURIComponent(face.name), onclick: () => dialog.close() }, displayName(face.name))))),
			)
		} catch (error) {
			dialog.append(message('This photo is not available.', true), close)
		}
		openPopup(dialog)
	}

	/** A popup with its sections listed on the left, like the settings of the Files app */
	async function settingsDialog() {
		const dialog = el('dialog', { className: 'dks-settings', 'aria-labelledby': 'dks-settings-title' })
		const status = el('div')
		const act = async (action, text) => {
			try {
				await action()
				status.replaceChildren(message(text))
				return true
			} catch (error) {
				status.replaceChildren(message(error.message, true))
				return false
			}
		}
		const section = (title, ...children) => el('section', {}, el('h3', {}, title), ...children)
		let sections
		try {
			const settings = await api('GET', '/settings')
			const folder = el('input', { type: 'text', id: 'dks-folder', value: settings.folder, placeholder: '/Photos' })
			const photosApp = el('input', { type: 'checkbox', id: 'dks-photos', checked: settings.photosApp, className: 'checkbox' })
			let savedFolder = settings.folder
			const { synced, queued, failed, errors } = settings.status
			sections = [
				section('Photo folder',
					el('form', {
						className: 'dks-row',
						onsubmit: async (event) => {
							event.preventDefault()
							const value = folder.value
							if (await act(() => api('PUT', '/settings', { folder: value, photosApp: photosApp.checked }), 'Saved. The sync starts with the next background job.')) {
								savedFolder = value
							}
						},
					}, folder, el('button', { type: 'submit', className: 'primary' }, 'Save')),
					message('For a group folder, only one member needs to choose it. All members then see the people and labels in it. Leave empty to turn the sync off.'),
					message('The app only reads your photos. Tags, names and labels are changed in digiKam.'),
					message('Tag names are visible to all users of this Nextcloud, even if they cannot see the photos.')),
				section('Photos app',
					el('div', {}, photosApp, el('label', { htmlFor: 'dks-photos' }, 'Show people in the Photos app')),
					message({
						'': 'Everyone who can access the photos sees the people there too. New people can take a few minutes to appear.',
						'not-installed': 'This needs the Recognize app. It only has to be enabled, its face recognition can stay off.',
						'recognition-on': 'This is paused because face recognition is on in the Recognize app. Otherwise faces would appear twice.',
					}[settings.photosAppProblem])),
				section('Sync',
					message(`${synced} files synced, ${queued} waiting, ${failed} with problems`),
					el('button', { onclick: () => act(() => api('POST', '/sync'), 'The sync starts with the next background job.') }, 'Sync now'),
					el('ul', {}, ...errors.map((error) => el('li', {},
						el('a', { href: OC.generateUrl('/f/' + error.fileId) }, `File ${error.fileId}`), `: ${error.message}`)))),
			]
			folder.setAttribute('aria-label', 'Photo folder')
			photosApp.addEventListener('change', async () => {
				if (!await act(() => api('PUT', '/settings', { folder: savedFolder, photosApp: photosApp.checked }), 'Saved.')) {
					photosApp.checked = !photosApp.checked
				}
			})
		} catch (error) {
			sections = [message(error.message, true)]
		}
		dialog.append(
			el('div', { className: 'dks-row dks-settings-header' },
				el('h2', { id: 'dks-settings-title' }, 'digiKam settings'),
				el('button', { 'aria-label': 'Close', title: 'Close', onclick: () => dialog.close() }, '✕')),
			el('div', { className: 'dks-settings-body' },
				el('ul', {}, ...sections.filter((s) => s.tagName === 'SECTION').map((s) => el('li', {},
					el('button', { onclick: () => s.scrollIntoView({ behavior: 'smooth' }) }, s.firstChild.textContent)))),
				el('div', { className: 'dks-settings-content' }, ...sections)),
			status,
		)
		openPopup(dialog)
	}

	async function route() {
		const hash = location.hash.slice(1)
		toggleSidebar(false)
		try {
			// The start page loads the sidebar itself
			if (hash !== '' && document.getElementById('dks-nav').childElementCount === 0) {
				await loadSidebar()
			}
			if (hash.startsWith('person/')) {
				await personView(decodeURIComponent(hash.slice(7)))
			} else if (/^label\/(rating|color|pick)\/\d$/.test(hash)) {
				const [, kind, value] = hash.split('/')
				await labelView(kind, Number(value))
			} else {
				await peopleView()
			}
		} catch (error) {
			show(message(error.message, true))
		}
		markCurrent()
	}

	window.addEventListener('hashchange', route)
	document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', route) : route()
})()
