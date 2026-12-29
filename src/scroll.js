/** @return {Element|null} the element that scrolls the given one, null for the page itself */
export function scrollerOf(element) {
	let scroller = element.parentElement
	while (scroller && !/auto|scroll/.test(getComputedStyle(scroller).overflowY)) {
		scroller = scroller.parentElement
	}
	return scroller
}

const observers = new Map()
const callbacks = new WeakMap()

/**
 * Calls back with true when the element comes into or close to the view, and with false when it leaves.
 *
 * @return {function()} stops it
 */
export function watchVisibility(element, callback) {
	const root = scrollerOf(element)
	let shared = observers.get(root)
	if (!shared) {
		const observer = new IntersectionObserver((entries) => {
			entries.forEach(({ target, isIntersecting }) => callbacks.get(target)?.(isIntersecting))
		}, { root, rootMargin: '600px 0px' })
		shared = { observer, count: 0 }
		observers.set(root, shared)
	}
	shared.count++
	callbacks.set(element, callback)
	shared.observer.observe(element)
	let stopped = false
	return () => {
		if (stopped) {
			return
		}
		stopped = true
		callbacks.delete(element)
		shared.observer.unobserve(element)
		if (--shared.count === 0) {
			shared.observer.disconnect()
			observers.delete(root)
		}
	}
}
