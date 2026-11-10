/**
 * Table of Contents Controller — WordPress Interactivity API store (dpma/toc).
 *
 * The only DECLARATIVE part is active-link highlighting: the scroll-spy writes
 * the active heading id to the region's `activeId` context, and each TOC link
 * derives `.active` / `aria-current` from it via `data-wp-class` / `data-wp-bind`
 * — replacing the per-scroll loop that imperatively re-painted every link.
 *
 * Everything else is irreducibly imperative and lives in the `init` callback:
 * the IntersectionObserver-based scroll-spy, smooth-scroll on click, keyboard
 * navigation, and the viewport-conditional mobile toggle. Heading ids are NOT
 * generated here: the server writes them onto the body headings in the same
 * pass that builds the TOC links, so the two cannot disagree. This is an
 * honest PARTIAL fit — the store removes the repaint loop, not the DOM/scroll
 * plumbing. Active state is derived from `getContext()` (reactive), never
 * `getElement()`, so it survives hydration when the store registers late.
 *
 * Sections read: where the shared reading-reach tracker runs on the page, an
 * entry is marked read once every block of its section has been seen — from its
 * heading to the next heading of the same or a higher level. The tracker owns
 * the measuring; this store only maps its seen-block set onto the entries, on
 * each `dpma:reading-reach` update (no polling, no layout reads). The read entry
 * gets `.is-read` (a check drawn by CSS) and a visually hidden suffix from the
 * frontend config island. With no tracker or no JavaScript nothing is marked.
 * The server says whether the tracker runs on the page (`state.trackReading`,
 * set on the document view when read-time capture is on). Only then is the
 * tracker module fetched, with `import()`: the docs portal shares this store but
 * never starts the tracker, so it downloads none of it. The tracker is a module
 * singleton, so a block seen before the import resolved is caught by the first
 * read of its seen set.
 *
 * Markup contract (see render of .dpma-toc-wrapper):
 *   - body h2/h3 headings carry the `id` each TOC link points at (server-set)
 *   - wrapper: data-wp-interactive="dpma/toc"
 *              data-wp-context='{ "activeId": "" }'
 *              data-wp-init="callbacks.init"
 *   - each link: data-wp-context='{ "linkId": "<heading id>" }'
 *                data-wp-class--active, data-wp-bind--aria-current,
 *                data-wp-class--is-read; its last child is an empty
 *                .screen-reader-text span with data-wp-text="state.readText"
 *                (the whole read phrase, once the section is read)
 *
 * @module @dpma/document-toc
 * @package
 */

import { store, getContext, getElement } from '@wordpress/interactivity';
import { getConfig } from 'dpma-config';

const CONFIG = {
	stickyOffset: 120,
};

/**
 * Whether the TOC is currently in its collapsible (accordion) layout.
 *
 * Reads the `--dpma-toc-collapsible` sentinel that `document.css` sets inside
 * its `@container (max-width: 900px)` block. This must NOT be re-derived from
 * `window.innerWidth`: the collapse is driven by a container query against
 * `.dpma-document-wrapper`'s own rendered width (`container-type: inline-size`),
 * and a theme that constrains the template to a narrow content column leaves a
 * wide viewport with a narrow wrapper. The two numbers disagreed over a real
 * range of widths, and where they disagreed the CSS collapsed the TOC while the
 * JS toggle refused to run — an unopenable TOC (audit 2026-08-12: JS-A-01,
 * A11Y-01, A11Y-02).
 *
 * @param {HTMLElement} wrapper - The `.dpma-toc-wrapper` element.
 * @return {boolean} True when the collapsed/accordion layout is active.
 */
function isCollapsible( wrapper ) {
	return (
		window
			.getComputedStyle( wrapper )
			.getPropertyValue( '--dpma-toc-collapsible' )
			.trim() === '1'
	);
}

/**
 * The current URL fragment as a heading id.
 *
 * `location.hash` is percent-encoded for non-ASCII text (`#%E6%97%A5...`), while
 * the server writes the literal id (`日本語`) onto the heading and the TOC link.
 * Decode before comparing so a typed or pasted fragment pins the right link.
 * A malformed escape falls back to the raw fragment.
 *
 * @return {string} The decoded fragment without the leading `#`, or ''.
 */
function readHashId() {
	const raw = window.location.hash.slice( 1 );
	try {
		return decodeURIComponent( raw );
	} catch ( error ) {
		return raw;
	}
}

/**
 * The heading level of a heading element (`H2` -> 2).
 *
 * @param {Element} heading - An `h1`-`h6` element.
 * @return {number} Level 1-6.
 */
function headingLevel( heading ) {
	return Number( heading.tagName.charAt( 1 ) );
}

/**
 * The block range of every TOC entry's section.
 *
 * A section runs from its heading's block to the block of the next heading of
 * the same or a higher level, or to the end of the document. Every body heading
 * bounds a section, including one the TOC does not list (an `h4`, or a heading
 * with no usable id), so an entry never claims the blocks of a sibling section.
 *
 * @param {Object}      tracker      The reading-reach module (`getTotalBlocks`, `getBlockIndex`).
 * @param {Element}     documentBody - The document content container.
 * @param {Set<string>} linkIds      Heading ids the TOC links to.
 * @return {Array<{id: string, start: number, end: number}>} One range per entry
 *         with at least one block; `end` is exclusive.
 */
function buildSections( tracker, documentBody, linkIds ) {
	const { getBlockIndex, getTotalBlocks } = tracker;
	const total = getTotalBlocks();
	const headings = Array.from(
		documentBody.querySelectorAll( 'h1, h2, h3, h4, h5, h6' )
	);
	const sections = [];
	headings.forEach( function ( heading, position ) {
		if ( ! heading.id || ! linkIds.has( heading.id ) ) {
			return;
		}
		const level = headingLevel( heading );
		let end = total;
		for ( let next = position + 1; next < headings.length; next++ ) {
			if ( headingLevel( headings[ next ] ) <= level ) {
				end = getBlockIndex( headings[ next ] );
				break;
			}
		}
		const start = getBlockIndex( heading );
		if ( start >= 0 && start < end ) {
			sections.push( { id: heading.id, start, end } );
		}
	} );
	return sections;
}

/**
 * Prefix sums of the seen-block set: `counts[ i ]` is how many of blocks
 * `0 .. i - 1` have been seen, so a section's seen count is one subtraction.
 *
 * @param {number[]} seen  Seen block indices.
 * @param {number}   total Block count.
 * @return {Uint32Array} `total + 1` running counts.
 */
function seenPrefixCounts( seen, total ) {
	const flags = new Uint8Array( total );
	seen.forEach( function ( index ) {
		if ( index >= 0 && index < total ) {
			flags[ index ] = 1;
		}
	} );
	const counts = new Uint32Array( total + 1 );
	for ( let i = 0; i < total; i++ ) {
		counts[ i + 1 ] = counts[ i ] + flags[ i ];
	}
	return counts;
}

/**
 * Mark TOC entries read as their sections are seen.
 *
 * Runs only where the server says the reading-reach tracker runs
 * (`trackReading`) and the island carries the screen-reader sentence (a
 * translated `{title}, read` with a `{title}` token): a check with no spoken
 * equivalent would leave the state to sight alone. Read is final for the page
 * view (a seen block stays seen), so a read section is dropped from the work
 * list, and the listener is removed once every entry is read.
 *
 * @param {Object}   tocState     The store's state (`trackReading`, `readIds`, `readPhrases`).
 * @param {Element}  documentBody The document content container.
 * @param {NodeList} tocLinks     The TOC links.
 */
function trackSectionsRead( tocState, documentBody, tocLinks ) {
	if ( true !== tocState.trackReading ) {
		return;
	}
	const i18n = getConfig( 'dpma-frontend-config' ).i18n || {};
	const label =
		'string' === typeof i18n.tocSectionRead ? i18n.tocSectionRead : '';
	if ( ! documentBody || ! label.includes( '{title}' ) ) {
		return;
	}

	import( 'dpma-reading-reach' ).then(
		function ( tracker ) {
			mapSectionsRead( tracker, tocState, documentBody, tocLinks, label );
		},
		function () {
			// The tracker could not be fetched: nothing is marked, the list is
			// otherwise unchanged.
		}
	);
}

/**
 * Subscribe to the tracker and map its seen set onto the TOC entries.
 *
 * @param {Object}   tracker      The reading-reach module.
 * @param {Object}   tocState     The store's state.
 * @param {Element}  documentBody The document content container.
 * @param {NodeList} tocLinks     The TOC links.
 * @param {string}   label        The screen-reader sentence, with a `{title}` token.
 */
function mapSectionsRead( tracker, tocState, documentBody, tocLinks, label ) {
	const { isReadingReachActive, subscribeToReadingReach, getSeenIndices, getTotalBlocks } =
		tracker;
	const linkIds = new Set(
		Array.from( tocLinks ).map( function ( link ) {
			return ( link.getAttribute( 'href' ) || '' ).replace( '#', '' );
		} )
	);

	const linksById = new Map();
	Array.from( tocLinks ).forEach( function ( link ) {
		linksById.set(
			( link.getAttribute( 'href' ) || '' ).replace( '#', '' ),
			link
		);
	} );

	let sections = null;
	let lastSeenCount = -1;
	let unsubscribe = null;

	const refresh = function () {
		// The tracker may start before or after this store hydrates; until it
		// runs there is nothing to map.
		if ( ! isReadingReachActive() ) {
			return;
		}
		if ( null === sections ) {
			sections = buildSections( tracker, documentBody, linkIds );
		}
		const seen = getSeenIndices();
		if ( seen.length === lastSeenCount ) {
			return;
		}
		lastSeenCount = seen.length;

		const counts = seenPrefixCounts( seen, getTotalBlocks() );
		const newlyRead = [];
		sections = sections.filter( function ( section ) {
			const done =
				counts[ section.end ] - counts[ section.start ] ===
				section.end - section.start;
			if ( done ) {
				newlyRead.push( section.id );
			}
			return ! done;
		} );
		if ( newlyRead.length > 0 ) {
			// The translated sentence is completed with each entry's title, so
			// the read state is announced as one phrase in the translator's word
			// order. It also becomes the link's name: otherwise the title would
			// be read twice, once as the link text and once inside the phrase.
			const phrases = {};
			newlyRead.forEach( function ( id ) {
				const link = linksById.get( id );
				const title = link ? ( link.textContent || '' ).trim() : '';
				phrases[ id ] = label.split( '{title}' ).join( title );
				if ( link ) {
					link.setAttribute( 'aria-label', phrases[ id ] );
				}
			} );
			// Phrases first, then new arrays, so every entry's derived state
			// re-evaluates once with its phrase already in place.
			tocState.readPhrases = Object.assign( {}, tocState.readPhrases, phrases );
			tocState.readIds = tocState.readIds.concat( newlyRead );
		}
		if ( 0 === sections.length && unsubscribe ) {
			unsubscribe();
			unsubscribe = null;
		}
	};

	unsubscribe = subscribeToReadingReach( refresh );
	// The tracker's updates before this import resolved were not heard; read its
	// current set once now.
	refresh();
}

const { state } = store( 'dpma/toc', {
	state: {
		/*
		 * Sections read (see trackSectionsRead()). Store state, not region
		 * context: there is one TOC per page, and state exists before any
		 * entry's bindings first evaluate, so every entry subscribes to it.
		 * `trackReading` is set by the server, never here: it follows the
		 * read-time capture setting (`dpma_readtime_telemetry_enabled`).
		 */
		readIds: [],
		readPhrases: {},

		/**
		 * True when this link targets the active heading.
		 *
		 * @return {boolean} Whether this link is active.
		 */
		get isActive() {
			const ctx = getContext();
			return ctx.activeId === ctx.linkId;
		},

		/**
		 * `aria-current` value for this link ("true" when active, else removed).
		 *
		 * @return {string|boolean} "true" when active, otherwise false.
		 */
		get ariaCurrent() {
			const ctx = getContext();
			return ctx.activeId === ctx.linkId ? 'true' : false;
		},

		/**
		 * True once every block of this entry's section has been seen.
		 *
		 * @return {boolean} Whether this entry's section is read.
		 */
		get isRead() {
			return state.readIds.includes( getContext().linkId );
		},

		/**
		 * The visually hidden phrase of a read entry ("Scope, read"), else empty.
		 *
		 * @return {string} Screen-reader phrase for this entry.
		 */
		get readText() {
			return state.isRead
				? state.readPhrases[ getContext().linkId ] || ''
				: '';
		},
	},

	callbacks: {
		/**
		 * One-time setup on the TOC wrapper: scroll-spy (writes
		 * activeId), smooth-scroll clicks, keyboard nav, and the mobile toggle.
		 * All imperative — the Interactivity API does not abstract scroll
		 * position, focus, or viewport-conditional behaviour.
		 */
		init() {
			const { ref: wrapper } = getElement();
			const ctx = getContext();

			const tocTitle = wrapper.querySelector( '.dpma-toc-title' );
			const tocToggle = wrapper.querySelector( '.dpma-toc-toggle' );
			const tocList = wrapper.querySelector( '.dpma-toc-list' );
			const tocLinks = wrapper.querySelectorAll( '.dpma-toc-list a' );
			const documentBody = document.querySelector( '.dpma-document-body' );
			// Only headings that carry a server-set id can be a TOC target. The
			// script reads ids; it never invents them.
			const headings = documentBody
				? documentBody.querySelectorAll( 'h2[id], h3[id]' )
				: [];

			let isExpanded = false;
			let lastActive = '';
			// True while the URL hash owns the active link. Set on load from
			// location.hash and released the moment the reader scrolls (below).
			// Without it the IntersectionObserver's FIRST callback — which
			// fires asynchronously AFTER init() returns — overwrites the hash
			// target with whatever heading happens to sit in the trigger band,
			// so a deep link highlights the wrong entry.
			let hashPinned = false;

			// Release the pin on the first genuine scroll intent, so the
			// scroll-spy takes over as soon as the reader moves. `scroll` is
			// deliberately NOT used: the browser fires it while jumping to the
			// anchor, which would release the pin before the observer's first
			// callback and reinstate the bug. One shared function, so arming the
			// listeners again for a later pin never stacks duplicates.
			const releaseHashPin = function () {
				hashPinned = false;
			};

			/**
			 * Make an entry the active one and keep it so until the reader scrolls.
			 * Used for a deep link on load and for an explicit TOC click: a heading
			 * near the end of the document may never reach the scroll-spy's trigger
			 * band, so the navigation target, not the observer, is authoritative.
			 *
			 * @param {string} id Heading id.
			 */
			const pinActive = function ( id ) {
				ctx.activeId = id;
				lastActive = id;
				hashPinned = true;
				[ 'wheel', 'touchmove', 'keydown' ].forEach( function ( evt ) {
					window.addEventListener( evt, releaseHashPin, {
						passive: true,
						once: true,
					} );
				} );
			};

			// Initial active state from the URL hash. Applied BEFORE the
			// scroll-spy starts observing, and pinned, so a deep link wins
			// immediately and survives the observer's initial report.
			const hash = readHashId();
			if ( hash ) {
				pinActive( hash );
			}

			// Repaints the active entry from the scroll-spy's band map. Assigned
			// once the observer exists; a no-op where it cannot run.
			let paintFromBand = function () {};

			// Scroll-spy: an IntersectionObserver reports which heading has
			// crossed the sticky-offset trigger line and writes it to
			// context. Replaces a throttled scroll listener that read
			// getBoundingClientRect() for every heading on every tick — a
			// forced-layout read multiplied by heading count, competing
			// with any interaction in flight (see PERF-F10). The link
			// re-paint stays reactive (declarative bindings), no DOM loop
			// here. Mirrors the observer idiom + availability guard used
			// in assets/js/shared/reading-reach.js.
			if (
				headings.length > 0 &&
				typeof window !== 'undefined' &&
				'IntersectionObserver' in window
			) {
				const headingList = Array.from( headings );
				const inBand = new Map();

				paintFromBand = function () {
					// The band holds at most a couple of headings at once (e.g. an
					// h2 immediately followed by an h3). The one latest in document
					// order is the current section — mirrors the previous "last
					// heading whose top has been scrolled past" rule.
					let activeHeading = null;
					headingList.forEach( function ( heading ) {
						if ( inBand.get( heading ) ) {
							activeHeading = heading;
						}
					} );

					if ( activeHeading && activeHeading.id !== lastActive ) {
						lastActive = activeHeading.id;
						ctx.activeId = activeHeading.id;
					}
				};

				const spyObserver = new IntersectionObserver(
					function ( entries ) {
						entries.forEach( function ( entry ) {
							inBand.set( entry.target, entry.isIntersecting );
						} );

						// A deep link owns the active entry until the reader
						// scrolls. Keep the band map current, but do not paint.
						if ( hashPinned ) {
							return;
						}

						paintFromBand();
					},
					{
						root: null,
						// Top inset places the trigger line stickyOffset+20px
						// down from the viewport top (matching the old
						// scrollPosition threshold); bottom inset narrows
						// the band to the top 30% of the viewport.
						rootMargin:
							'-' +
							( CONFIG.stickyOffset + 20 ) +
							'px 0px -70% 0px',
						threshold: 0,
					}
				);

				headingList.forEach( function ( heading ) {
					inBand.set( heading, false );
					spyObserver.observe( heading );
				} );
			}

			// Sections read, from the shared reading-reach tracker's seen set.
			trackSectionsRead( state, documentBody, tocLinks );

			// History navigation (Back / Forward) and typed or in-page fragment
			// changes move the URL without any wheel, touch or key input, so the
			// pin set by an earlier click or deep link would otherwise hold the
			// OLD entry active. `pushState` in the click handler below fires
			// neither event, so a TOC click is not re-handled here. The fragment
			// owns the active entry when it names a TOC heading; otherwise the pin
			// is released and the scroll-spy takes over.
			const syncToLocation = function () {
				const id = readHashId();
				const isTocHeading =
					'' !== id &&
					Array.from( headings ).some( function ( heading ) {
						return heading.id === id;
					} );
				if ( isTocHeading ) {
					pinActive( id );
					return;
				}
				hashPinned = false;
				// Drop the entry the old fragment pinned, then repaint from the
				// band. Without the reset, returning to a position where no
				// heading is in the band (the top of the page) would never
				// repaint, leaving the previous entry highlighted.
				lastActive = '';
				ctx.activeId = '';
				paintFromBand();
			};
			window.addEventListener( 'popstate', syncToLocation );
			window.addEventListener( 'hashchange', syncToLocation );

			// Smooth-scroll on TOC link click.
			tocLinks.forEach( function ( link ) {
				link.addEventListener( 'click', function ( event ) {
					// Clear any earlier pin; a click on a real target pins that
					// target below.
					hashPinned = false;
					const targetId = link
						.getAttribute( 'href' )
						.replace( '#', '' );
					const targetElement = document.getElementById( targetId );
					if ( ! targetElement ) {
						return;
					}
					event.preventDefault();
					pinActive( targetId );
					const targetPosition =
						targetElement.getBoundingClientRect().top +
						window.scrollY -
						CONFIG.stickyOffset;
					// Honour prefers-reduced-motion, as search-highlight.js does.
					const prefersReduced = window.matchMedia(
						'(prefers-reduced-motion: reduce)'
					).matches;
					window.scrollTo( {
						top: targetPosition,
						behavior: prefersReduced ? 'auto' : 'smooth',
					} );
					history.pushState( null, null, '#' + targetId );
					targetElement.setAttribute( 'tabindex', '-1' );
					// preventScroll: a plain focus() scrolls the heading into view
					// itself, which can cancel the smooth scroll above and drop
					// the stickyOffset, leaving the heading under a sticky header.
					targetElement.focus( { preventScroll: true } );
					if ( isCollapsible( wrapper ) && isExpanded ) {
						closeToc();
					}
				} );
			} );

			/* `aria-expanded` on the title plus `display: none` on the list
			   already carry the collapsed state. The previous `aria-hidden`
			   writes on the list duplicated that, and contradicted it whenever
			   the two got out of step — a list marked aria-hidden="true" while
			   visibly expanded is removed from the accessibility tree, so a
			   screen-reader user could not reach a TOC they could see
			   (audit 2026-08-12, A11Y-02). */
			function openToc() {
				isExpanded = true;
				wrapper.classList.add( 'is-expanded' );
				tocToggle?.setAttribute( 'aria-expanded', 'true' );
			}

			function closeToc() {
				isExpanded = false;
				wrapper.classList.remove( 'is-expanded' );
				tocToggle?.setAttribute( 'aria-expanded', 'false' );
			}

			/* Apply the ARIA that belongs to the CURRENT layout, in both
			   directions, and only ever on the button. The heading keeps its
			   native `heading` role: the previous code stamped `role="button"`
			   onto the <h2>, which REPLACED that role, dropped the TOC out of
			   screen-reader heading navigation at exactly the width where a
			   heading jump matters most, and left the list's
			   `aria-labelledby` pointing at something reported as a button
			   (audit 2026-08-12, JS-A-12). The button's PRESENCE follows the
			   same sentinel that gates its behaviour: the server emits it
			   `hidden`, and it is un-hidden only in the collapsible layout.
			   It used to rely on a `display: none` in document.css, which the
			   [dpma_docs] portal does not load — leaving an inert,
			   focusable "collapsed" button beside an open list (A11Y-12). */
			function syncLayoutState() {
				if ( ! tocToggle ) {
					return;
				}

				const collapsible = isCollapsible( wrapper );
				tocToggle.hidden = ! collapsible;

				if ( collapsible ) {
					tocToggle.setAttribute(
						'aria-expanded',
						isExpanded ? 'true' : 'false'
					);
					return;
				}

				// Wide layout: the list is always visible; drop the state.
				wrapper.classList.remove( 'is-expanded' );
				isExpanded = false;
				tocToggle.setAttribute( 'aria-expanded', 'false' );
			}

			/* Observe the WRAPPER, not the window. The collapse is a container
			   query, so it can cross its threshold with no resize event at all
			   — a sidebar opening, a theme layout shift, or a font load can
			   change the wrapper's width while the viewport is untouched. */
			if ( typeof ResizeObserver !== 'undefined' ) {
				new ResizeObserver( syncLayoutState ).observe( wrapper );
			} else {
				/* Debounced. `{ passive: true }` is correct here but is NOT
				   rate control — it only stops the handler blocking the event,
				   it does not reduce invocations, and syncLayoutState() reads
				   a computed style (a forced style/layout read) on every one.
				   `resize` fires continuously through a drag or an orientation
				   change (audit 2026-08-12, JS-A-13). This branch only runs
				   where ResizeObserver is unavailable; the observer above
				   already fires once per settled layout change. */
				let resizeTimer;
				window.addEventListener(
					'resize',
					function () {
						clearTimeout( resizeTimer );
						resizeTimer = setTimeout( syncLayoutState, 150 );
					},
					{ passive: true }
				);
			}

			syncLayoutState();

			// Mobile toggle. No keydown handler: a real <button> is
			// keyboard-operable for free, which is half the point of JS-A-12.
			if ( tocToggle ) {
				const toggleToc = function () {
					if ( ! isCollapsible( wrapper ) ) {
						return;
					}
					if ( isExpanded ) {
						closeToc();
					} else {
						openToc();
					}
				};
				tocToggle.addEventListener( 'click', toggleToc );

				/* Keep the whole heading row tappable, which is what it was
				   before the button existed — losing that on touch would be a
				   real regression. Clicks that land on the button itself are
				   left alone so the toggle does not fire twice. */
				tocTitle?.addEventListener( 'click', function ( event ) {
					if ( event.target.closest( '.dpma-toc-toggle' ) ) {
						return;
					}
					toggleToc();
				} );

				/* The toggle is wired: the heading row is now a real tap
				   target, so the stylesheets give it a pointer cursor. The
				   collapse itself is gated earlier, on the pre-paint
				   `dpma-toc-js` class (F-S3-01). */
				wrapper.setAttribute( 'data-dpma-toc-ready', '' );
			}

			// Keyboard navigation within the list.
			if ( tocList ) {
				tocList.addEventListener( 'keydown', function ( event ) {
					const links = Array.from( tocLinks );
					const ownerDoc = event.target?.ownerDocument || document;
					const currentIndex = links.indexOf(
						ownerDoc.activeElement
					);
					switch ( event.key ) {
						case 'ArrowDown':
							event.preventDefault();
							if ( currentIndex < links.length - 1 ) {
								links[ currentIndex + 1 ].focus();
							}
							break;
						case 'ArrowUp':
							event.preventDefault();
							if ( currentIndex > 0 ) {
								links[ currentIndex - 1 ].focus();
							}
							break;
						case 'Home':
							event.preventDefault();
							links[ 0 ].focus();
							break;
						case 'End':
							event.preventDefault();
							links[ links.length - 1 ].focus();
							break;
						case 'Escape':
							if ( isExpanded ) {
								closeToc();
								/* The toggle, not the heading: the heading is
								   no longer given a tabindex, so focusing it
								   would silently drop focus to <body> and
								   strand the keyboard user at the top of the
								   document. */
								tocToggle?.focus();
							}
							break;
					}
				} );
			}

			// (Initial active state from the URL hash is applied ABOVE, before
			// the scroll-spy starts observing — see the hashPinned block. It
			// used to live here, after the observer was already running, which
			// is exactly why the observer's first callback clobbered it.)

			// (Initial ARIA is applied by syncLayoutState() above, which runs
			// once at init and again on every container-width crossing. It
			// used to be a one-shot `window.innerWidth` check here, so a TOC
			// that started wide and later narrowed never became operable.)
		},
	},
} );

/*
 * F-S3-01: tell the pre-paint marker (assets/js/document/toc-marker.js) that
 * this module ran, so it keeps `dpma-toc-js` and the narrow list stays
 * collapsed from the first frame. Marked when the store registers, not in
 * `init`: Interactivity hydration yields between regions and can run after
 * `load`, where the marker would read a missing class as a failed module and
 * re-open the list. Re-adding `dpma-toc-js` restores the gate if the marker
 * revoked it early.
 */
document.documentElement.classList.add( 'dpma-toc-js', 'dpma-toc-ready' );
