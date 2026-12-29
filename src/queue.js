/**
 * Runs a limited number of jobs at a time. What comes next is decided at the last
 * moment, so it can depend on what is in view by then.
 *
 * @param {number} limit
 * @return {function({start: function(function()): function(), priority: function(): number}): function()}
 *     adds a job and returns a function to cancel it. start() gets a function to call when the job is
 *     done, and returns one that aborts it. The lowest priority() goes first.
 */
export function createQueue(limit) {
	const waiting = new Set()
	let running = 0
	let scheduled = false

	function schedule() {
		if (!scheduled) {
			scheduled = true
			// Wait for all jobs that are added at once
			queueMicrotask(() => {
				scheduled = false
				next()
			})
		}
	}

	function next() {
		if (running >= limit || waiting.size === 0) {
			return
		}
		const sorted = [...waiting].map((job) => [job.priority(), job]).sort(([a], [b]) => a - b)
		for (const [, job] of sorted.slice(0, limit - running)) {
			waiting.delete(job)
			running++
			job.finish = () => {
				job.finish = null
				running--
				schedule()
			}
			job.abort = job.start(() => job.finish?.())
		}
	}

	return ({ start, priority }) => {
		const job = { start, priority, finish: null, abort: null }
		waiting.add(job)
		schedule()
		return () => {
			if (!waiting.delete(job) && job.finish) {
				job.abort()
				job.finish()
			}
		}
	}
}
