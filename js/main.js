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
		root().replaceChildren(...children)
	}

	function message(text, isError = false) {
		return el('p', { className: isError ? 'dks-error' : 'dks-hint', role: isError ? 'alert' : 'status' }, text)
	}

	function askName(title, value) {
		return new Promise((resolve) => {
			const input = el('input', { type: 'text', value, maxLength: 200, 'aria-label': 'Name' })
			const dialog = el('dialog', { className: 'dks-dialog' },
				el('form', { method: 'dialog', onsubmit: () => { dialog.returnValue = 'save' } },
					el('h3', {}, title), input,
					el('div', { className: 'dks-row' },
						el('button', { type: 'button', onclick: () => dialog.close('') }, 'Cancel'),
						el('button', { type: 'submit', className: 'primary' }, 'Save'))))
			dialog.addEventListener('close', () => {
				dialog.remove()
				const name = input.value.trim()
				resolve(dialog.returnValue === 'save' && name !== '' && name !== value ? name : null)
			})
			document.body.append(dialog)
			dialog.showModal()
			input.select()
		})
	}

	// ---- views

	function photoGrid(ids) {
		return ids.length === 0 ? message('No photos.') : el('ul', { className: 'dks-grid' }, ...ids.map((id) => el('li', {},
			el('button', { className: 'dks-photo', 'aria-label': 'Open photo', onclick: () => photoView(id) },
				el('img', { src: preview(id, 512), alt: '', loading: 'lazy' })))))
	}

	function labelSection(kind, counts) {
		const { title, values } = LABELS[kind]
		// Best rating first
		const used = Object.keys(counts).map(Number).sort((a, b) => kind === 'rating' ? b - a : a - b)
		return used.length === 0 ? null : el('section', {}, el('h3', {}, title), el('ul', { className: 'dks-row' },
			...used.map((value) => el('li', {}, el('a', { className: 'button', href: `#label/${kind}/${value}` },
				kind === 'color' ? el('span', { className: 'dks-swatch', style: { background: COLORS[value] } }) : null,
				`${values[value]} (${counts[value]})`)))))
	}

	async function overview() {
		const [people, labels] = await Promise.all([api('GET', '/people'), api('GET', '/labels')])
		const header = el('div', { className: 'dks-row' }, el('h2', {}, 'digiKam'),
			el('a', { className: 'button', href: '#settings' }, 'Settings'))
		const sections = Object.keys(LABELS).map((kind) => labelSection(kind, labels[kind])).filter(Boolean)
		if (people.length === 0 && sections.length === 0) {
			show(header, message('Nothing here yet. Choose your photo folder in the settings, or ask the person who manages the shared folder to do so. New photos appear after the next background job.'))
			return
		}
		show(header, ...sections, ...(people.length === 0 ? [] : [el('section', {}, el('h3', {}, 'People'),
			el('ul', { className: 'dks-grid' }, ...people.map((person) => el('li', {},
				el('a', { href: '#person/' + encodeURIComponent(person.name) },
					faceCrop(person.cover),
					el('strong', {}, displayName(person.name)),
					el('span', {}, plural(person.count)))))))]))
	}

	async function labelView(kind, value) {
		const ids = await api('GET', `/labels/${kind}/${value}`)
		show(
			el('div', { className: 'dks-row' },
				el('a', { className: 'button', href: '#' }, 'Back'),
				el('h2', {}, `${LABELS[kind].title}: ${LABELS[kind].values[value]}`)),
			photoGrid(ids),
		)
	}

	async function personView(name) {
		const ids = await api('GET', '/people/photos?name=' + encodeURIComponent(name))
		const status = el('div')
		const rename = async () => {
			const newName = await askName(`Rename ${displayName(name)}`, name)
			if (newName === null) {
				return
			}
			try {
				await api('POST', '/people/rename', { name, newName })
				location.hash = '#person/' + encodeURIComponent(newName)
			} catch (error) {
				status.replaceChildren(message(error.message, true))
			}
		}
		show(
			el('div', { className: 'dks-row' },
				el('a', { className: 'button', href: '#' }, 'Back'),
				el('h2', {}, displayName(name)),
				name === '' ? null : el('button', { onclick: rename }, 'Rename')),
			status,
			photoGrid(ids),
		)
	}

	async function photoView(fileId) {
		const dialog = el('dialog', { className: 'dks-viewer' })
		dialog.addEventListener('close', () => { dialog.remove(); route() })
		const render = (photo, error = null) => {
			const change = async (action) => {
				try {
					render(await action())
				} catch (e) {
					render(photo, e.message)
				}
			}
			const url = `/photos/${fileId}/faces/`
			dialog.replaceChildren(
				el('div', { className: 'dks-row' },
					el('h3', {}, photo.name),
					el('a', { className: 'button', href: OC.generateUrl('/f/' + fileId) }, 'Show in Files'),
					el('button', { onclick: () => dialog.close() }, 'Close')),
				el('div', { className: 'dks-stage' },
					el('img', { src: preview(fileId, 2048), alt: photo.name }),
					...photo.faces.filter((face) => face.w > 0).map((face) => el('span', {
						className: 'dks-box',
						title: displayName(face.name),
						style: { left: face.x * 100 + '%', top: face.y * 100 + '%', width: face.w * 100 + '%', height: face.h * 100 + '%' },
					}, el('span', {}, displayName(face.name))))),
				...(error ? [message(error, true)] : []),
				el('div', { className: 'dks-row dks-labels' }, ...Object.entries(LABELS).map(([kind, { title, values }]) => el('label', {}, `${title} `,
					el('select', {
						disabled: !photo.editable,
						onchange: (event) => change(() => api('PUT', `/photos/${fileId}/labels/${kind}`, { value: Number(event.target.value) })),
					}, ...values.map((name, value) => el('option', { value, selected: value === (photo.labels[kind] ?? 0) }, name ?? 'None')))))),
				el('ul', { className: 'dks-faces' }, ...photo.faces.map((face) => el('li', { className: 'dks-row' },
					el('span', {}, displayName(face.name)),
					photo.editable ? el('button', {
						onclick: async () => {
							const name = await askName('Who is this?', face.name)
							if (name !== null) {
								change(() => api('PUT', url + face.id, { name }))
							}
						},
					}, 'Change') : null,
					photo.editable ? el('button', { onclick: () => change(() => api('DELETE', url + face.id)) }, 'Remove') : null))),
			)
		}
		try {
			render(await api('GET', '/photos/' + fileId))
		} catch (error) {
			dialog.append(message('This photo is not available.', true), el('button', { onclick: () => dialog.close() }, 'Close'))
		}
		document.body.append(dialog)
		dialog.showModal()
	}

	async function settingsView() {
		const settings = await api('GET', '/settings')
		const folder = el('input', { type: 'text', id: 'dks-folder', value: settings.folder, placeholder: '/Photos' })
		const writeBack = el('input', { type: 'checkbox', id: 'dks-write', checked: settings.writeBack, className: 'checkbox' })
		const photosApp = el('input', { type: 'checkbox', id: 'dks-photos', checked: settings.photosApp, className: 'checkbox' })
		const photosHint = {
			'': 'Everyone who can access the photos sees the people there too. New people can take a few minutes to appear.',
			'not-installed': 'This needs the Recognize app. It only has to be enabled, its face recognition can stay off.',
			'recognition-on': 'This is paused because face recognition is on in the Recognize app. Otherwise faces would appear twice.',
		}[settings.photosAppProblem]
		const status = el('div')
		const act = async (action, text) => {
			try {
				await action()
				status.replaceChildren(message(text))
			} catch (error) {
				status.replaceChildren(message(error.message, true))
			}
		}
		const { synced, queued, failed, errors } = settings.status
		show(
			el('div', { className: 'dks-row' }, el('a', { className: 'button', href: '#' }, 'Back'), el('h2', {}, 'Settings')),
			el('form', {
				className: 'dks-settings',
				onsubmit: (event) => {
					event.preventDefault()
					act(() => api('PUT', '/settings', { folder: folder.value, writeBack: writeBack.checked, photosApp: photosApp.checked }),
						'Saved. The sync starts with the next background job.')
				},
			},
			el('label', { htmlFor: 'dks-folder' }, 'Photo folder'), folder,
			message('For a group folder, only one member needs to choose it. All members then see the people and labels in it. Leave empty to turn the sync off.'),
			el('div', {}, writeBack, el('label', { htmlFor: 'dks-write' }, 'Write changes from Nextcloud into the photos')),
			message('Off: digiKam decides, Nextcloud only shows its data. On: tags, names and labels that anyone with write access changes in Nextcloud are saved inside the JPEG files. Keep a backup.'),
			el('div', {}, photosApp, el('label', { htmlFor: 'dks-photos' }, 'Show people in the Photos app')),
			message(photosHint),
			message('Tag names are visible to all users of this Nextcloud, even if they cannot see the photos.'),
			el('div', { className: 'dks-row' },
				el('button', { type: 'submit', className: 'primary' }, 'Save'),
				el('button', { type: 'button', onclick: () => act(() => api('POST', '/sync'), 'The sync starts with the next background job.') }, 'Sync now'))),
			status,
			message(`${synced} files synced, ${queued} waiting, ${failed} with problems`),
			el('ul', {}, ...errors.map((error) => el('li', {},
				el('a', { href: OC.generateUrl('/f/' + error.fileId) }, `File ${error.fileId}`), `: ${error.message}`))),
		)
	}

	async function route() {
		const hash = location.hash.slice(1)
		try {
			if (hash === 'settings') {
				await settingsView()
			} else if (hash.startsWith('person/')) {
				await personView(decodeURIComponent(hash.slice(7)))
			} else if (/^label\/(rating|color|pick)\/\d$/.test(hash)) {
				const [, kind, value] = hash.split('/')
				await labelView(kind, Number(value))
			} else {
				await overview()
			}
		} catch (error) {
			show(message(error.message, true))
		}
	}

	window.addEventListener('hashchange', route)
	document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', route) : route()
})()
