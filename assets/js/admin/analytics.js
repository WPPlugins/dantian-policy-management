/**
 * Analytics Dashboard Module.
 *
 * Initializes search trend and views charts using native canvas rendering.
 *
 * @module @dpma/analytics
 * @package
 */

import { getConfig } from 'dpma-config';
import { formatPositional, markDisclosureReady, pluralText } from 'dpma-utils';

let i18n = {};

/**
 * Number formatter for axis ticks and bar value labels, built at init from the
 * viewing user's locale (the island's `locale`, a BCP 47 tag) so chart numbers
 * match the `number_format_i18n` figures in the tables beside them.
 *
 * @type {Intl.NumberFormat}
 */
let numberFormat = new Intl.NumberFormat();

/**
 * Build the chart number formatter for a locale tag.
 *
 * An unknown or malformed tag falls back to the browser's default locale
 * rather than throwing.
 *
 * @param {string} locale - BCP 47 locale tag from the island.
 * @return {Intl.NumberFormat} Formatter.
 */
function createNumberFormat(locale) {
	try {
		return new Intl.NumberFormat(locale || undefined);
	} catch (error) {
		return new Intl.NumberFormat();
	}
}

/**
 * Redraw callbacks keyed by chart canvas.
 *
 * @type {Map<HTMLCanvasElement, Function>}
 */
const redrawCallbacks = new Map();

/**
 * Canvases sharing one observed container, keyed by that container.
 *
 * @type {Map<Element, HTMLCanvasElement[]>}
 */
const canvasesByContainer = new Map();

/**
 * CSS-pixel width each canvas was last drawn at, so a resize notification that
 * does not change a chart's width is skipped.
 *
 * @type {WeakMap<HTMLCanvasElement, number>}
 */
const drawnWidths = new WeakMap();

/**
 * Size handed over by the ResizeObserver for the next draw of a canvas, so the
 * redraw does not read layout (clientWidth/clientHeight) back after the
 * previous chart's canvas writes.
 *
 * @type {WeakMap<HTMLCanvasElement, {width: number, height: number}>}
 */
const sizeHints = new WeakMap();

/**
 * Canvases whose container changed width since they were last drawn.
 *
 * @type {Set<HTMLCanvasElement>}
 */
const pendingRedraws = new Set();

let resizeFrame = null;
let resizeObserver = null;

/**
 * Show fallback message when chart rendering is unavailable.
 *
 * @param {HTMLElement|null} container - Container element.
 */
function showChartFallback(container) {
	if (!container) {
		return;
	}

	while (container.firstChild) {
		container.removeChild(container.firstChild);
	}

	const wrapper = document.createElement('div');
	wrapper.className = 'dpma-chart-fallback';

	const text = document.createElement('p');

	const strong = document.createElement('strong');
	strong.textContent = i18n.chartUnavailable || '';
	text.appendChild(strong);
	text.appendChild(document.createElement('br'));

	const small = document.createElement('small');
	small.textContent = i18n.chartUnavailableHelp || '';
	text.appendChild(small);

	wrapper.appendChild(text);
	container.appendChild(wrapper);
}

/**
 * Parse JSON chart data from a script element.
 *
 * @param {HTMLElement|null} dataElement - Script element with JSON data.
 * @return {Object|null} Parsed chart data object or null when parsing fails.
 */
function parseChartData(dataElement) {
	if (!dataElement) {
		return null;
	}

	try {
		return JSON.parse(dataElement.textContent || '{}');
	} catch (error) {
		return null;
	}
}

/**
 * Chart colour tokens: palette key => [custom property, fallback].
 *
 * The palette lives in admin-analytics.css so it is measured and maintained
 * with the rest of the admin colours; the literal is only the fallback for a
 * page where the stylesheet did not load.
 *
 * @type {Object<string, string[]>}
 */
const CHART_TOKENS = {
	series1: ['--dpma-admin-chart-series-1', '#2271b1'],
	series1Fill: ['--dpma-admin-chart-series-1-fill', 'rgba(34, 113, 177, 0.12)'],
	series2: ['--dpma-admin-chart-series-2', '#008a20'],
	series2Fill: ['--dpma-admin-chart-series-2-fill', 'rgba(0, 138, 32, 0.10)'],
	series3: ['--dpma-admin-chart-series-3', '#c74a00'],
	series3Fill: ['--dpma-admin-chart-series-3-fill', 'rgba(199, 74, 0, 0.10)'],
	grid: ['--dpma-admin-chart-grid', 'rgba(0, 0, 0, 0.08)'],
	track: ['--dpma-admin-chart-track', 'rgba(0, 0, 0, 0.06)'],
	text: ['--dpma-admin-chart-text', '#666'],
	textStrong: ['--dpma-admin-chart-text-strong', '#333'],
	plate: ['--dpma-admin-chart-plate', '#023047'],
	plateText: ['--dpma-admin-chart-plate-text', '#fff'],
	barViews: ['--dpma-admin-chart-bar-views', 'rgba(34, 113, 177, 0.8)'],
	barDownloads: [
		'--dpma-admin-chart-bar-downloads',
		'rgba(34, 113, 177, 0.75)',
	],
};

/**
 * Resolve a chart's colour tokens once, at init.
 *
 * One computed-style read per chart, taken before any canvas write: a redraw
 * never reads style, so a batch of redraws is pure writes (no forced style
 * recalculation between one chart's canvas resize and the next). The tokens
 * only change with an admin colour-scheme switch, which reloads the page.
 *
 * @param {HTMLCanvasElement} canvas - Chart canvas.
 * @return {Readonly<Object<string, string>>} Resolved colours, keyed as CHART_TOKENS.
 */
function resolveChartPalette(canvas) {
	const style = globalThis.getComputedStyle(canvas.parentElement || canvas);
	const palette = {};
	Object.keys(CHART_TOKENS).forEach((key) => {
		const [property, fallback] = CHART_TOKENS[key];
		palette[key] = style.getPropertyValue(property).trim() || fallback;
	});
	return Object.freeze(palette);
}

/**
 * Prepare a responsive canvas context.
 *
 * @param {HTMLCanvasElement} canvas - Chart canvas.
 * @return {{ctx: CanvasRenderingContext2D, width: number, height: number}|null} Canvas context and responsive dimensions, or null if unavailable.
 */
function getResponsiveCanvasContext(canvas) {
	const ctx = canvas.getContext('2d');
	if (!ctx) {
		return null;
	}

	const container = canvas.parentElement;
	// A ResizeObserver redraw supplies the measured size (contentRect — no
	// layout read); the first draw has no hint and measures the container once.
	const hint = sizeHints.get(canvas);
	sizeHints.delete(canvas);
	const devicePixelRatio = globalThis.devicePixelRatio || 1;
	// Size to the container, never past it: a floor wider than a phone-width
	// card forced every chart (and the page) into horizontal scroll (WCAG
	// 1.4.10). Narrow canvases degrade instead — fewer x labels, shorter
	// truncated bar labels. 640 is the fallback for a container that has no
	// layout box yet (a hidden tab panel reports 0).
	const width = Math.max(
		1,
		Math.floor(
			(hint && hint.width) || (container && container.clientWidth) || 640
		)
	);
	const height = Math.max(
		220,
		Math.floor(
			(hint && hint.height) ||
				(container && container.clientHeight) ||
				300
		)
	);
	drawnWidths.set(canvas, width);

	canvas.width = Math.floor(width * devicePixelRatio);
	canvas.height = Math.floor(height * devicePixelRatio);
	// The drawn size is a runtime value, so it travels as custom properties
	// that .dpma-chart-container canvas consumes (admin-analytics.css).
	canvas.style.setProperty('--dpma-chart-w', `${width}px`);
	canvas.style.setProperty('--dpma-chart-h', `${height}px`);

	ctx.setTransform(devicePixelRatio, 0, 0, devicePixelRatio, 0, 0);
	ctx.clearRect(0, 0, width, height);

	return { ctx, width, height };
}

/**
 * Compute a rounded axis maximum and whole-number step so evenly-spaced grid
 * ticks never collide after rounding.
 *
 * Dividing an arbitrary maxValue into `gridSteps` equal fractional slices and
 * rounding each one independently (the previous approach) produces duplicate
 * labels whenever maxValue isn't a multiple of gridSteps — e.g. maxValue = 3
 * with 4 steps rounds to 3, 2, 2, 1, 0 (a repeated "2"). Rounding the step
 * size up to a whole number first, then deriving the axis max from it,
 * guarantees every tick is a distinct integer.
 *
 * @param {number} maxValue  - Largest data value in the series.
 * @param {number} gridSteps - Number of grid intervals (ticks = gridSteps + 1).
 * @return {{axisMax: number, step: number}} Rounded axis maximum and per-tick step.
 */
function computeNiceAxisScale(maxValue, gridSteps) {
	const safeMax = Math.max(1, maxValue);
	const step = Math.max(1, Math.ceil(safeMax / gridSteps));
	return { axisMax: step * gridSteps, step };
}

/**
 * Draw a line chart.
 *
 * @param {HTMLCanvasElement}                                                         canvas            - Chart canvas.
 * @param {Object}                                                                    model             - Chart model.
 * @param {string[]}                                                                  model.labels      - X-axis labels.
 * @param {Array<{label: string, data: number[], color: string, fillColor?: string}>} model.series      - Data series.
 * @param {string}                                                                    model.gridColor   - Grid line colour (resolved once at init).
 * @param {string}                                                                    model.textColor   - Axis label colour (resolved once at init).
 * @param {string}                                                                    model.legendColor - Legend label colour (resolved once at init).
 */
function drawLineChart(canvas, model) {
	const context = getResponsiveCanvasContext(canvas);
	if (!context) {
		return;
	}

	const { ctx, width, height } = context;
	const labels = Array.isArray(model.labels) ? model.labels : [];
	const series = Array.isArray(model.series) ? model.series : [];

	if (labels.length === 0 || series.length === 0) {
		return;
	}

	// A reduce, not Math.max(...values): spreading a long series into the
	// argument list throws a RangeError past the engine's argument limit.
	const maxValue = series.reduce(
		(seriesMax, item) =>
			item.data.reduce(
				(max, value) => Math.max(max, Number(value) || 0),
				seriesMax
			),
		1
	);
	const left = 46;
	const right = 16;
	const top = 20;
	const bottom = 34;
	const plotWidth = width - left - right;
	const plotHeight = height - top - bottom;
	const gridSteps = 4;
	const { axisMax, step: axisStep } = computeNiceAxisScale(
		maxValue,
		gridSteps
	);
	const xStep = labels.length > 1 ? plotWidth / (labels.length - 1) : 0;

	ctx.font = '11px sans-serif';
	ctx.textAlign = 'right';
	ctx.textBaseline = 'middle';

	const gridColor = model.gridColor;
	const textColor = model.textColor;

	for (let step = 0; step <= gridSteps; step++) {
		const value = axisStep * (gridSteps - step);
		const y = top + (step * plotHeight) / gridSteps;

		ctx.strokeStyle = gridColor;
		ctx.lineWidth = 1;
		ctx.beginPath();
		ctx.moveTo(left, y);
		ctx.lineTo(width - right, y);
		ctx.stroke();

		ctx.fillStyle = textColor;
		ctx.fillText(numberFormat.format(value), left - 8, y);
	}

	// About 60px per label keeps date labels from colliding; capped at 6 on
	// wide canvases and floored at 2 (first and last) on the narrowest.
	const maxXLabels = Math.max(2, Math.min(6, Math.floor(plotWidth / 60)));
	const xLabelStep = Math.max(1, Math.ceil(labels.length / maxXLabels));
	ctx.textAlign = 'center';
	ctx.textBaseline = 'top';
	ctx.fillStyle = textColor;
	for (let index = 0; index < labels.length; index += 1) {
		if (index % xLabelStep !== 0 && index !== labels.length - 1) {
			continue;
		}
		const x = left + index * xStep;
		// Keep an edge label inside the canvas instead of clipping it.
		const halfLabel = ctx.measureText(labels[index]).width / 2;
		const labelX = Math.min(
			Math.max(x, halfLabel),
			Math.max(halfLabel, width - halfLabel)
		);
		ctx.fillText(labels[index], labelX, height - bottom + 8);
	}

	series.forEach((item) => {
		const points = item.data.map((value, index) => {
			const numericValue = Number(value) || 0;
			const x = left + index * xStep;
			const y = top + (1 - numericValue / axisMax) * plotHeight;
			return { x, y };
		});

		if (points.length === 0) {
			return;
		}

		if (item.fillColor) {
			ctx.beginPath();
			ctx.moveTo(points[0].x, top + plotHeight);
			points.forEach((point) => ctx.lineTo(point.x, point.y));
			ctx.lineTo(points[points.length - 1].x, top + plotHeight);
			ctx.closePath();
			ctx.fillStyle = item.fillColor;
			ctx.fill();
		}

		ctx.beginPath();
		points.forEach((point, index) => {
			if (index === 0) {
				ctx.moveTo(point.x, point.y);
			} else {
				ctx.lineTo(point.x, point.y);
			}
		});
		ctx.strokeStyle = item.color;
		ctx.lineWidth = 2;
		ctx.stroke();

		ctx.fillStyle = item.color;
		points.forEach((point) => {
			ctx.beginPath();
			ctx.arc(point.x, point.y, 2.5, 0, Math.PI * 2);
			ctx.fill();
		});
	});

	if (series.length > 1) {
		const legendY = 6;
		let legendX = left;
		ctx.textAlign = 'left';
		ctx.textBaseline = 'middle';
		ctx.font = '12px sans-serif';
		series.forEach((item) => {
			ctx.fillStyle = item.color;
			ctx.fillRect(legendX, legendY, 10, 10);
			ctx.fillStyle = model.legendColor;
			ctx.fillText(item.label, legendX + 14, legendY + 5);
			legendX += 14 + ctx.measureText(item.label).width + 14;
		});
	}
}

/**
 * Format a bar chart value label, choosing the whole phrase for the value
 * (UXR-011 — a bare string suffix always rendered "1 views"). The count isn't
 * known in PHP at config-print time, so PHP ships every plural form the locale
 * has (`Dpma\Plural_Forms`) as a pattern with a `%s` for the number
 * ("%s view" / "%s views") and `pluralText()` picks the one for the value —
 * three-to-six-form languages get 5 and 22 right, which a one/other pair
 * could not (audit 2026-10-06, F19-03). The number goes into the pattern with
 * `formatPositional()`, so a translator decides where it sits in the phrase.
 *
 * The plural table is a mandatory island contract (the server tests pin that it
 * ships), so there is no English fallback here: `pluralText()` is handed empty
 * ones and the label is just the number if the table is ever absent.
 *
 * @param {number}                                   value - Bar value.
 * @param {{forms: string[], map: string}|undefined} table - Plural table from the island (`Dpma\Plural_Forms`).
 * @return {string} Formatted "<value> <unit>" label.
 */
function formatValueLabel(value, table) {
	const formatted = numberFormat.format(value);
	const pattern = pluralText(table, value, '', '');
	return pattern ? formatPositional(pattern, formatted) : formatted;
}

/**
 * Draw a horizontal bar chart.
 *
 * @param {HTMLCanvasElement} canvas               - Chart canvas.
 * @param {Object}            model                - Chart model.
 * @param {string[]}          model.labels         - Bar labels.
 * @param {number[]}          model.data           - Bar values.
 * @param {string}            model.color          - Bar color.
 * @param {string}            model.trackColor     - Bar track colour (resolved once at init).
 * @param {string}            model.textColor      - Bar label colour (resolved once at init).
 * @param {string}            model.valueColor     - Value label colour beside the bar (resolved once at init).
 * @param {string}            model.plateColor     - Opaque plate behind a value label drawn inside the bar (resolved once at init).
 * @param {string}            model.plateTextColor - Value label colour on the plate (resolved once at init).
 * @param {Object}            model.valueSuffix    - Plural table from the island for the value label suffix.
 */
function drawHorizontalBarChart(canvas, model) {
	const context = getResponsiveCanvasContext(canvas);
	if (!context) {
		return;
	}

	const { ctx, width, height } = context;
	const labels = Array.isArray(model.labels) ? model.labels : [];
	const values = Array.isArray(model.data)
		? model.data.map((value) => Number(value) || 0)
		: [];

	if (labels.length === 0 || values.length === 0) {
		return;
	}

	// Dynamically size the label area based on available width.
	let maxLabelChars = 20;
	if (width >= 700) {
		maxLabelChars = 40;
	} else if (width >= 500) {
		maxLabelChars = 28;
	} else if (width < 340) {
		maxLabelChars = 12;
	}
	const truncatedLabels = labels.map((label) =>
		label.length > maxLabelChars
			? `${label.slice(0, maxLabelChars - 1)}…`
			: label
	);

	ctx.font = '11px sans-serif';
	const measuredMax = Math.max(
		...truncatedLabels.map((l) => ctx.measureText(l).width)
	);
	const left = Math.min(
		Math.floor(measuredMax) + 16,
		Math.floor(width * 0.4)
	);

	const right = 60;
	const top = 16;
	const bottom = 16;
	const plotWidth = width - left - right;
	const plotHeight = height - top - bottom;
	const barGap = 8;
	const barHeight = Math.max(
		8,
		(plotHeight - barGap * (labels.length - 1)) / labels.length
	);
	const maxValue = Math.max(1, ...values);
	const trackColor = model.trackColor;

	ctx.textBaseline = 'middle';

	truncatedLabels.forEach((label, index) => {
		const y = top + index * (barHeight + barGap);
		const value = values[index];
		const barWidth = (value / maxValue) * plotWidth;

		ctx.fillStyle = model.textColor;
		ctx.textAlign = 'right';
		ctx.fillText(label, left - 8, y + barHeight / 2);

		ctx.fillStyle = trackColor;
		ctx.fillRect(left, y, plotWidth, barHeight);

		ctx.fillStyle = model.color;
		ctx.fillRect(left, y, barWidth, barHeight);

		const valueLabel = formatValueLabel(value, model.valueSuffix);
		const labelWidth = ctx.measureText(valueLabel).width;
		const spaceOutside = width - (left + barWidth + 8);

		if (labelWidth <= spaceOutside) {
			// Default placement: outside the bar, to its right.
			ctx.fillStyle = model.valueColor;
			ctx.textAlign = 'left';
			ctx.fillText(valueLabel, left + barWidth + 8, y + barHeight / 2);
		} else {
			// The bar is near full width — the label doesn't fit in the
			// space to its right (UXR-007). Render it inside the bar
			// instead. `model.color` is painted at < 1 alpha, so text
			// sitting directly on it doesn't reliably clear the 4.5:1
			// WCAG 2.2 AA threshold; paint an opaque backing plate first
			// so the white label always sits on a guaranteed-dark,
			// full-opacity background (contrast ratio ~9.6:1).
			const plateWidth = Math.min(barWidth, labelWidth + 12);
			const plateX = left + barWidth - plateWidth;
			ctx.fillStyle = model.plateColor;
			ctx.fillRect(plateX, y, plateWidth, barHeight);

			ctx.fillStyle = model.plateTextColor;
			ctx.textAlign = 'right';
			ctx.fillText(valueLabel, left + barWidth - 8, y + barHeight / 2);
		}
	});
}

/**
 * Run the redraws queued by the ResizeObserver, once per frame.
 *
 * Sizes were already measured by the observer (contentRect), so this pass only
 * writes: no chart reads layout between another chart's canvas writes.
 */
function flushRedraws() {
	resizeFrame = null;
	const batch = Array.from(pendingRedraws);
	pendingRedraws.clear();
	batch.forEach((canvas) => {
		const callback = redrawCallbacks.get(canvas);
		if (callback) {
			callback();
		}
	});
}

/**
 * Queue a coalesced redraw (one animation frame, however many notifications).
 */
function scheduleRedraw() {
	if (resizeFrame !== null) {
		return;
	}
	resizeFrame = globalThis.requestAnimationFrame(flushRedraws);
}

/**
 * Handle container resize notifications.
 *
 * Only a changed width redraws a chart (height is fixed by CSS), and the size
 * comes from the notification, not from a layout read.
 *
 * @param {ResizeObserverEntry[]} entries - Resize entries.
 */
function onContainerResize(entries) {
	entries.forEach((entry) => {
		const width = Math.round(entry.contentRect.width);
		// A hidden container (0 wide) has nothing to size to; it redraws when
		// it becomes visible and reports a real width.
		if (width < 1) {
			return;
		}
		(canvasesByContainer.get(entry.target) || []).forEach((canvas) => {
			if (drawnWidths.get(canvas) === width) {
				return;
			}
			sizeHints.set(canvas, {
				width,
				height: Math.round(entry.contentRect.height),
			});
			pendingRedraws.add(canvas);
		});
	});
	if (pendingRedraws.size > 0) {
		scheduleRedraw();
	}
}

/**
 * Redraw every chart (fallback when ResizeObserver is unavailable).
 */
function redrawAllCharts() {
	redrawCallbacks.forEach((_callback, canvas) => pendingRedraws.add(canvas));
	scheduleRedraw();
}

/**
 * Register a redraw callback for a responsive chart and watch its container.
 *
 * The first paint comes from the ResizeObserver's initial notification, which
 * carries the container size (contentRect), so no chart reads layout between
 * another chart's canvas writes. Without ResizeObserver the callback runs
 * immediately instead.
 *
 * @param {HTMLCanvasElement} canvas   - Chart canvas.
 * @param {Function}          callback - Redraw callback.
 */
function registerRedraw(canvas, callback) {
	redrawCallbacks.set(canvas, callback);

	const container = canvas.parentElement;
	if (!container || typeof globalThis.ResizeObserver !== 'function') {
		// Nothing will notify us of a size: draw now, measuring the container.
		callback();
		return;
	}
	if (!resizeObserver) {
		resizeObserver = new globalThis.ResizeObserver(onContainerResize);
	}
	const canvases = canvasesByContainer.get(container) || [];
	canvases.push(canvas);
	canvasesByContainer.set(container, canvases);
	resizeObserver.observe(container);
}

/**
 * Initialize search trend chart.
 */
function initSearchTrendChart() {
	const canvas = document.getElementById('dpma-search-trend-chart');
	const dataElement = document.getElementById('dpma-chart-data');

	if (!canvas || !dataElement) {
		return;
	}

	const chartData = parseChartData(dataElement);
	if (
		!chartData ||
		!Array.isArray(chartData.labels) ||
		!Array.isArray(chartData.data)
	) {
		showChartFallback(canvas.parentElement);
		return;
	}

	const palette = resolveChartPalette(canvas);

	const draw = () => {
		drawLineChart(canvas, {
			gridColor: palette.grid,
			textColor: palette.text,
			legendColor: palette.textStrong,
			labels: chartData.labels,
			series: [
				{
					label: i18n.searchesLabel || '',
					data: chartData.data,
					color: palette.series1,
					fillColor: palette.series1Fill,
				},
			],
		});
	};

	registerRedraw(canvas, draw);
}

/**
 * Initialize views chart.
 */
function initViewsChart() {
	const canvas = document.getElementById('dpma-views-chart');
	const dataElement = document.getElementById('dpma-views-chart-data');

	if (!canvas || !dataElement) {
		return;
	}

	const chartData = parseChartData(dataElement);
	if (
		!chartData ||
		!Array.isArray(chartData.labels) ||
		!Array.isArray(chartData.data)
	) {
		showChartFallback(canvas.parentElement);
		return;
	}

	const palette = resolveChartPalette(canvas);

	const draw = () => {
		drawHorizontalBarChart(canvas, {
			trackColor: palette.track,
			textColor: palette.text,
			valueColor: palette.textStrong,
			plateColor: palette.plate,
			plateTextColor: palette.plateText,
			labels: chartData.labels,
			data: chartData.data,
			color: palette.barViews,
			valueSuffix: i18n.viewsLabelPlural,
		});
	};

	registerRedraw(canvas, draw);
}

/**
 * Initialize view trend chart (views + visitors over time).
 */
function initViewTrendChart() {
	const canvas = document.getElementById('dpma-view-trend-chart');
	const dataElement = document.getElementById('dpma-view-trend-data');

	if (!canvas || !dataElement) {
		return;
	}

	const chartData = parseChartData(dataElement);
	if (
		!chartData ||
		!Array.isArray(chartData.labels) ||
		!Array.isArray(chartData.views)
	) {
		showChartFallback(canvas.parentElement);
		return;
	}

	/* Visitors are counted only when identity tracking is on. When the metric
	   cannot be measured the server sends the series empty (or leaves it out),
	   and plotting nothing is right: a guest counts as a visitor per view, so a
	   drawn line would just repeat Views beside a note saying the metric is
	   unavailable (audit 2026-10-06, F02-03). */
	const hasVisitors =
		Array.isArray(chartData.visitors) && chartData.visitors.length > 0;

	const palette = resolveChartPalette(canvas);

	const draw = () => {
		const series = [
			{
				label: i18n.viewsSeriesLabel || '',
				data: chartData.views,
				color: palette.series1,
				fillColor: palette.series1Fill,
			},
		];
		if (hasVisitors) {
			series.push({
				label: i18n.visitorsSeriesLabel || '',
				data: chartData.visitors,
				color: palette.series2,
				fillColor: palette.series2Fill,
			});
		}
		drawLineChart(canvas, {
			gridColor: palette.grid,
			textColor: palette.text,
			legendColor: palette.textStrong,
			labels: chartData.labels,
			series,
		});
	};

	registerRedraw(canvas, draw);
}

/**
 * Initialize downloads bar chart.
 */
function initDownloadsChart() {
	const canvas = document.getElementById('dpma-downloads-chart');
	const dataElement = document.getElementById('dpma-downloads-chart-data');

	if (!canvas || !dataElement) {
		return;
	}

	const chartData = parseChartData(dataElement);
	if (
		!chartData ||
		!Array.isArray(chartData.labels) ||
		!Array.isArray(chartData.data)
	) {
		showChartFallback(canvas.parentElement);
		return;
	}

	const palette = resolveChartPalette(canvas);

	const draw = () => {
		drawHorizontalBarChart(canvas, {
			trackColor: palette.track,
			textColor: palette.text,
			valueColor: palette.textStrong,
			plateColor: palette.plate,
			plateTextColor: palette.plateText,
			labels: chartData.labels,
			data: chartData.data,
			color: palette.barDownloads,
			valueSuffix: i18n.downloadsLabelPlural,
		});
	};

	registerRedraw(canvas, draw);
}

/**
 * Initialize download trend line chart.
 */
function initDownloadTrendChart() {
	const canvas = document.getElementById('dpma-download-trend-chart');
	const dataElement = document.getElementById('dpma-download-trend-data');

	if (!canvas || !dataElement) {
		return;
	}

	const chartData = parseChartData(dataElement);
	if (
		!chartData ||
		!Array.isArray(chartData.labels) ||
		!Array.isArray(chartData.downloads) ||
		!Array.isArray(chartData.users)
	) {
		showChartFallback(canvas.parentElement);
		return;
	}

	const palette = resolveChartPalette(canvas);

	const draw = () => {
		drawLineChart(canvas, {
			gridColor: palette.grid,
			textColor: palette.text,
			legendColor: palette.textStrong,
			labels: chartData.labels,
			series: [
				{
					label: i18n.downloadsSeriesLabel || '',
					data: chartData.downloads,
					color: palette.series1,
					fillColor: palette.series1Fill,
				},
				{
					label: i18n.downloadUsersSeriesLabel || '',
					data: chartData.users,
					color: palette.series3,
					fillColor: palette.series3Fill,
				},
			],
		});
	};

	registerRedraw(canvas, draw);
}

/**
 * Wire the "Show all / Show fewer" toggle on the Top Searches table.
 *
 * The overflow rows live in their own <tbody id="dpma-top-searches-extra">,
 * which is what the button's aria-controls points at — the rows previously had
 * no shared id, so the toggle could maintain aria-expanded but could not name
 * what it expanded (JS-B-14). Toggling the container is also one `hidden`
 * write instead of N.
 *
 * The server renders every row visible and the toggle's wrapper `hidden`, so
 * without JavaScript all rows show and no dead control does. It also tags the
 * overflow <tbody> `dpma-pre-collapsed`, which the admin disclosure marker
 * (disclosure-marker.js) hides from the first frame, so the rows never paint
 * open and then collapse under the cards below. The module owns the collapsed
 * state from here: it sets `hidden`, drops the tag and reveals the toggle only
 * once it works. A tagged <tbody> with no working toggle is left visible.
 */
function initTopSearchToggle() {
	const toggles = document.querySelectorAll('[data-dpma-top-search-toggle]');
	toggles.forEach((btn) => {
		const container = btn.closest('.dpma-top-searches');
		if (!container) {
			return;
		}
		const extras = container.querySelector('#dpma-top-searches-extra');
		if (!extras) {
			return;
		}
		extras.hidden = true;
		extras.classList.remove('dpma-pre-collapsed');
		btn.setAttribute('aria-expanded', 'false');
		const wrap = btn.closest('.dpma-top-searches__toggle-wrap');
		if (wrap) {
			wrap.hidden = false;
		}
		btn.addEventListener('click', () => {
			const expanded = btn.getAttribute('aria-expanded') === 'true';
			extras.hidden = expanded;
			btn.setAttribute('aria-expanded', expanded ? 'false' : 'true');
			btn.textContent = expanded
				? btn.dataset.showAll || ''
				: btn.dataset.showFewer || '';
		});
	});

	// Overflow rows the loop above did not take over have no toggle to reach
	// them: show them rather than leave them hidden by the marker.
	document
		.querySelectorAll('#dpma-top-searches-extra.dpma-pre-collapsed')
		.forEach((extras) => extras.classList.remove('dpma-pre-collapsed'));
}

function init() {
	const config = getConfig('dpma-analytics-config');
	i18n = config.i18n || {};
	numberFormat = createNumberFormat(config.locale);

	initSearchTrendChart();
	initViewsChart();
	initViewTrendChart();
	initDownloadsChart();
	initDownloadTrendChart();
	initTopSearchToggle();
	// Every block the server tagged `dpma-pre-collapsed` is now under this
	// module's control; tell the marker not to withdraw its class.
	markDisclosureReady();

	// Without ResizeObserver (none of the supported browsers), fall back to the
	// viewport resize event.
	if (!resizeObserver && redrawCallbacks.size > 0) {
		globalThis.addEventListener('resize', redrawAllCharts, {
			passive: true,
		});
	}
}

if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', init);
} else {
	init();
}
