/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/* MikroTik Fleet and Device Dashboard adapter for the shared card chrome
 * (js/cards.js). The CactiCards controller owns drag/keyboard reorder, the
 * per-card tools and the debounced layout save; this adapter maps those hooks
 * to mikrotik.php's endpoints and adds the plugin's extras: the Site and Device
 * pickers, Cacti's timespan selector (the graph cards follow the session
 * timespan), an auto-refresh interval and a manual refresh-all. Card markup
 * uses the shared .cc* contract and the card bodies the shared .cc* chart
 * primitives. */

/* The endpoint/scope configuration for a grid, read from its data attributes. */
function mikrotikDashCfg(grid) {
	return {
		page:          grid.dataset.page          || 'mikrotik.php',
		cardAction:    grid.dataset.cardAction    || 'dashboard_card',
		layoutAction:  grid.dataset.layoutAction  || 'dashboard_layout',
		refreshAction: grid.dataset.refreshAction || 'dashboard_refresh',
		scopeParam:    grid.dataset.scopeParam    || '',
		scope:         grid.dataset.scope         || '',
		reload:        grid.dataset.reload        || 'mikrotik.php'
	};
}

/* Build a POST payload for a grid, adding the CSRF token and the grid's scope
 * parameter (the device id for the Device Dashboard, the site for the Fleet). */
function mikrotikDashPost(grid, extra) {
	var data = {__csrf_magic: csrfMagicToken};

	for (var key in extra) {
		if (Object.prototype.hasOwnProperty.call(extra, key)) {
			data[key] = extra[key];
		}
	}

	var cfg = mikrotikDashCfg(grid);

	if (cfg.scopeParam) {
		data[cfg.scopeParam] = cfg.scope;
	}

	return data;
}

/* Re-render a dashboard view in place through Cacti's ajax page loader rather
 * than a full browser navigation. Forced so re-selecting a URL that matches the
 * current one (e.g. after changing the refresh interval) still reloads. */
function mikrotikDashLoad(url) {
	var sep = url.indexOf('?') === -1 ? '?' : '&';

	loadPageNoHeader(url + sep + 'header=false', false, true);
}

/* Make a container's sortable headers focusable and screen-reader friendly. */
function mikrotikDashPrepSortHeaders(container) {
	if (!container) {
		return;
	}

	container.querySelectorAll('th.mikrotikDashSortable').forEach(function(th) {
		if (!th.hasAttribute('tabindex')) {
			th.setAttribute('tabindex', '0');
		}
		if (!th.hasAttribute('aria-sort')) {
			th.setAttribute('aria-sort', 'none');
		}
	});
}

/* Show (or clear) a layout-save error in the toolbar's live-region status span so
 * a rejected save is not silently lost on the next reload. */
function mikrotikDashShowSaveStatus(message) {
	var el = document.querySelector('.mikrotikDashSaveStatus');

	if (!el) {
		return;
	}

	if (message) {
		el.textContent = message;
		el.removeAttribute('hidden');
	} else {
		el.textContent = '';
		el.setAttribute('hidden', 'hidden');
	}
}

/* Sort a card table by the clicked column header, toggling asc/desc. Numeric
 * columns (data-sort="num") sort by the cell's data-sort-value when present. */
function mikrotikDashSortTable(th) {
	var table = th.closest('table');

	if (!table) {
		return;
	}

	var tbody   = table.tBodies[0];
	var headers = Array.prototype.slice.call(th.parentNode.children);
	var index   = headers.indexOf(th);
	var numeric = th.getAttribute('data-sort') === 'num';
	var asc     = th.getAttribute('aria-sort') !== 'ascending';

	headers.forEach(function(header) {
		if (header !== th) {
			header.setAttribute('aria-sort', 'none');
		}
	});

	th.setAttribute('aria-sort', asc ? 'ascending' : 'descending');

	var rows = Array.prototype.slice.call(tbody.rows).filter(function(row) {
		return !row.classList.contains('mikrotikDashEmptyRow');
	});

	rows.sort(function(a, b) {
		var x = mikrotikDashCellValue(a.cells[index], numeric);
		var y = mikrotikDashCellValue(b.cells[index], numeric);

		if (x < y) {
			return asc ? -1 : 1;
		}
		if (x > y) {
			return asc ? 1 : -1;
		}
		return 0;
	});

	rows.forEach(function(row) {
		tbody.appendChild(row);
	});
}

/* The sort key of a cell: its data-sort-value when set, else its text; numeric
 * columns parse to a number so 9 sorts below 10. */
function mikrotikDashCellValue(cell, numeric) {
	if (!cell) {
		return numeric ? 0 : '';
	}

	var raw = cell.hasAttribute('data-sort-value') ? cell.getAttribute('data-sort-value') : cell.textContent;

	if (numeric) {
		var value = Number.parseFloat(raw);
		return Number.isNaN(value) ? 0 : value;
	}

	return (raw || '').trim().toLowerCase();
}

/* Delegate clicks and keyboard activation on a container's sortable headers. */
function mikrotikDashBindSort(container, namespace) {
	if (!container) {
		return;
	}

	mikrotikDashPrepSortHeaders(container);

	$(container).off('click.' + namespace).on('click.' + namespace, 'th.mikrotikDashSortable', function() {
		mikrotikDashSortTable(this);
	});

	$(container).off('keydown.' + namespace).on('keydown.' + namespace, 'th.mikrotikDashSortable', function(event) {
		if (event.key === 'Enter' || event.key === ' ' || event.key === 'Spacebar') {
			event.preventDefault();
			mikrotikDashSortTable(this);
		}
	});
}

/* Cacti's page timer reads the refreshPage, refreshMSeconds and refreshIsLogout
 * globals, and while a dashboard is shown with Refresh set they point at it.
 * Cacti's ajax navigation cancels every timer and interval (clearAllTimeouts())
 * and the next page's footer normally arms its own timer. If, once the grid has
 * left the screen without another dashboard grid taking its place, the globals
 * still point at this dashboard, put back the timer Cacti's footer arms without
 * a page refresh (data-core-timer), so the dashboard cannot be loaded over the
 * page shown now. A MutationObserver is used because, unlike a timer, it
 * survives that sweep, and runs after Cacti has swapped the page in. It watches
 * the whole body: page loads empty #main, but top-tab loads replace
 * #cactiContent, the parent of #main. */
function mikrotikDashGuardPageTimer(grid, gridSelector, match) {
	var timer  = $(grid).data('coreTimer');
	var target = $('body').get(0);

	if (window.mikrotikDashTimerGuard) {
		window.mikrotikDashTimerGuard.disconnect();
		window.mikrotikDashTimerGuard = null;
	}

	if (!timer || !target || typeof window.MutationObserver !== 'function') {
		return;
	}

	var observer = new MutationObserver(function() {
		if ($(grid).closest('body').length) {
			return;
		}

		observer.disconnect();

		if (window.mikrotikDashTimerGuard === observer) {
			window.mikrotikDashTimerGuard = null;
		}

		if ($(gridSelector).length || typeof window.refreshPage !== 'string' || !match.test(window.refreshPage)) {
			return;
		}

		if (typeof window.myRefresh !== 'undefined') {
			clearTimeout(window.myRefresh);
		}

		window.refreshIsLogout = timer.logout === true;
		window.refreshPage     = timer.page || ((window.urlPath || '/') + 'index.php');

		// Cacti's "never" timers (99999999 s) exceed what setTimeout() accepts and
		// would fire at once; setupPageTimeout() arms nothing while it is undefined.
		window.refreshMSeconds = timer.seconds * 1000 <= 2147483647 ? timer.seconds * 1000 : undefined;

		if (typeof window.refreshMSeconds !== 'undefined' && typeof window.setupPageTimeout === 'function') {
			window.setupPageTimeout();
		}
	});

	observer.observe(target, {childList: true, subtree: true});
	window.mikrotikDashTimerGuard = observer;
}

/* The value of a Site filter selection (its option values): the selected site
 * ids in ascending order joined by ',', or -1 (all Sites) when All Sites (-1)
 * is selected or nothing is. */
function mikrotikDashSiteValue(selected) {
	var values = (selected || []).map(function(value) {
		return Number.parseInt(value, 10);
	}).filter(function(value) {
		return !Number.isNaN(value);
	}).sort(function(a, b) {
		return a - b;
	});

	return values.length && values.indexOf(-1) === -1 ? values.join(',') : '-1';
}

/* Apply the Site filter's All Sites rule to its selected values after the
 * user checked or unchecked one: All Sites (-1) clears every other Site, any
 * other Site clears All Sites, and an empty selection becomes All Sites.
 * Returns the values to select. */
function mikrotikDashSiteExclusive(selected, value, checked) {
	var all    = String(value) === '-1';
	var values = (selected || []).map(String).filter(function(option) {
		return !checked || (all ? option === '-1' : option !== '-1');
	});

	return values.length ? values : ['-1'];
}

/* Redraw an open select2 dropdown's checkboxes to match the selection. */
function mikrotikDashSiteRedraw(instance) {
	if (instance && instance.results && instance.results.setClasses) {
		instance.results.setClasses();
	}
}

/* Wire the multi-select Site filter (select#site.mikrotikSiteFilter). Where
 * Cacti ships select2 the filter carries Cacti core's select2-multi-count class
 * and core's applySkin() turns it into its "N Selected" control; the All Sites
 * rule is applied through select2's own events so the open dropdown redraws.
 * Older Cacti releases get jQuery UI MultiSelect without its header. Either
 * way the dashboard reloads once, when the closed selection differs from the
 * current scope. */
function mikrotikDashSiteFilter(cfg) {
	$('select.mikrotikSiteFilter').each(function() {
		var filter = $(this);

		function apply() {
			var site = mikrotikDashSiteValue(filter.val());

			if (site !== String(cfg.scope) && filter.data('url')) {
				mikrotikDashLoad(filter.data('url') + encodeURIComponent(site));
			}
		}

		filter.off('.mikrotikSite');

		if (filter.hasClass('select2-multi-count')) {
			filter.on('select2:select.mikrotikSite', function(event) {
				var instance = filter.data('select2');

				if (!instance) {
					return;
				}

				if (String(event.params.data.id) === '-1') {
					filter.find('option:selected').not('[value="-1"]').each(function() {
						instance.trigger('unselect', {data: {id: this.value, text: this.text, element: this}});
					});
				} else {
					var all = filter.find('option[value="-1"]:selected');

					if (all.length) {
						instance.trigger('unselect', {data: {id: '-1', text: all.text(), element: all[0]}});
					}
				}

				mikrotikDashSiteRedraw(instance);
			}).on('select2:unselect.mikrotikSite', function() {
				var instance = filter.data('select2');
				var all      = filter.find('option[value="-1"]');

				if (instance && all.length && !filter.find('option:selected').length) {
					instance.trigger('select', {data: {id: '-1', text: all.text(), element: all[0]}});
				}

				mikrotikDashSiteRedraw(instance);
			}).on('select2:close.mikrotikSite', apply);
		} else if (typeof $.fn.multiselect === 'function') {
			filter.multiselect({
				noneSelectedText: filter.data('selectAllText'),
				selectedText: filter.data('selectedText'),
				selectedList: 2,
				header: false,
				height: 'auto',
				click: function(event, ui) {
					// The widget updates the <option>s only after this callback returns.
					setTimeout(function() {
						filter.val(mikrotikDashSiteExclusive(filter.val(), ui.value, ui.checked));
						filter.multiselect('refresh');
					}, 0);
				},
				close: apply
			});
		} else {
			filter.on('change.mikrotikSite', apply);
		}
	});
}
/* Wire a dashboard grid to the shared card chrome plus the plugin's extras:
 * the Site/Device pickers, Cacti's timespan selector, the auto-refresh
 * interval and the manual refresh-all. */
function initMikrotikDashboard() {
	$(function() {
		var grid = document.getElementById('mikrotik_dashboard');

		if (!grid || !window.CactiCards) {
			return;
		}

		var cfg = mikrotikDashCfg(grid);

		mikrotikDashGuardPageTimer(grid, '#mikrotik_dashboard', /plugins\/mikrotik\/mikrotik\.php\?action=(dashboard|fleet)\b/);

		function catalogue() {
			return typeof mikrotikDashCatalog !== 'undefined' ? mikrotikDashCatalog : null;
		}

		function syncAddOptions() {
			var add = document.getElementById('mikrotik_dashboard_add');
			var cat = catalogue();

			if (!add || !cat) {
				return;
			}

			var present = {};

			grid.querySelectorAll('.ccCard').forEach(function(card) {
				if (card.dataset.card) {
					present[card.dataset.card] = true;
				}
			});

			while (add.options.length > 1) {
				add.remove(1);
			}

			Object.keys(cat).forEach(function(key) {
				if (!present[key]) {
					var option = document.createElement('option');
					option.value = key;
					option.textContent = cat[key];
					add.appendChild(option);
				}
			});
		}

		function fetchCard(id, expanded) {
			return $.post(cfg.page, mikrotikDashPost(grid, {action: cfg.cardAction, card: id, expanded: expanded ? '1' : '0'}), null, 'json').then(function(d) {
				return d && d.html ? d.html : null;
			});
		}

		function maximize(card) {
			var dialog = document.getElementById('mikrotik_dashboard_dialog');

			if (!dialog) {
				return;
			}

			var title = card.querySelector('.ccTitle');
			var body  = card.querySelector('.ccCardBody');

			dialog.innerHTML = '<div class="ccDialogBody">' + (body ? body.innerHTML : '') + '</div>';

			mikrotikDashBindSort(dialog, 'mikrotikdlgsort');

			$(dialog).dialog({
				modal: true,
				appendTo: 'body',
				width: Math.min(900, $(window).width() - 40),
				title: title ? title.textContent : ''
			});
		}

		var adapter = {
			addControl: 'mikrotik_dashboard_add',

			// The shared controller calls applyTheme after every swap (refresh,
			// resize, add and manual refresh-all). MikroTik has no per-card palette
			// to re-apply, but this is the hook that lets it re-enhance the sort
			// headers of freshly inserted, server-rendered markup so keyboard
			// users keep access to sorting after a refresh or re-add.
			applyTheme: function(g) {
				mikrotikDashPrepSortHeaders(g);
			},

			fetchCard: function(id, state) {
				return fetchCard(id, state && state.expanded);
			},

			onAddCard: function(id) {
				return fetchCard(id, false);
			},

			onLayoutChange: function(state) {
				var expanded = {};

				state.order.forEach(function(id) {
					if (state.cards[id] && state.cards[id].expanded) {
						expanded[id] = true;
					}
				});

				$.post(cfg.page, mikrotikDashPost(grid, {
					action: cfg.layoutAction,
					layout: JSON.stringify({order: state.order, expanded: expanded})
				}), null, 'json').done(function(d) {
					// Surface a server-side rejection (e.g. the 4096-char layout
					// cap) instead of letting the change silently revert on reload.
					mikrotikDashShowSaveStatus(d && d.error ? d.error : '');
				});

				syncAddOptions();
			},

			maximize: function(id, mode, card) {
				maximize(card);
			}
		};

		CactiCards.init(grid, adapter);
		syncAddOptions();
		mikrotikDashBindSort(grid, 'mikrotiksort');

		// Cacti 1.2.x upgrades the Add card <select> to Select2, which emits a
		// jQuery 'change' but not the native event the shared controller listens
		// for. Forward the jQuery change to a native one (guarding re-entry and
		// the controller's own value reset) so choosing a card restores it on
		// both the bundled and the core controllers.
		var addSelect = document.getElementById('mikrotik_dashboard_add');
		if (addSelect && window.jQuery) {
			$(addSelect).on('change', function() {
				if (addSelect.__ccBridging || !addSelect.value) {
					return;
				}
				addSelect.__ccBridging = true;
				addSelect.dispatchEvent(new Event('change', {bubbles: true}));
				addSelect.__ccBridging = false;
			});
		}

		// The Site (Fleet) and Device (Device Dashboard) pickers re-render the view
		// for the chosen scope; each carries the URL prefix its value completes.
		document.querySelectorAll('select.mikrotikDashPicker').forEach(function(picker) {
			$(picker).off('change.mikrotik').on('change.mikrotik', function() {
				if (this.value !== '' && picker.dataset.url) {
					mikrotikDashLoad(picker.dataset.url + encodeURIComponent(this.value));
				}
			});
		});

		mikrotikDashSiteFilter(cfg);

		// Changing the timespan re-renders the dashboard so Cacti's session timespan
		// selector picks up predefined_timespan, which drives the graph cards and
		// the RRD bullet queries.
		var timespan = document.getElementById('mikrotik_dashboard_timespan');
		if (timespan) {
			$(timespan).off('change.mikrotik').on('change.mikrotik', function() {
				var reload = cfg.reload;
				var sep = reload.indexOf('?') === -1 ? '?' : '&';
				mikrotikDashLoad(reload + sep + 'predefined_timespan=' + encodeURIComponent(this.value));
			});
		}

		// Changing the interval persists the preference through a CSRF-protected
		// POST (never a drive-by GET), then re-renders so Cacti's page refresh arms
		// the new interval. If the save fails the dropdown rolls back.
		var interval = document.getElementById('mikrotik_dashboard_refresh');
		if (interval) {
			$(interval).off('change.mikrotik').on('change.mikrotik', function() {
				$.post(cfg.page, mikrotikDashPost(grid, {action: cfg.refreshAction, refresh: this.value}), null, 'json').always(function() {
					mikrotikDashLoad(cfg.reload);
				});
			});
		}

		var refreshNow = document.getElementById('mikrotik_dashboard_refresh_now');
		if (refreshNow) {
			$(refreshNow).off('click.mikrotik').on('click.mikrotik', function() {
				var icon = this.querySelector('.fa, .fas');
				var cards = Array.prototype.slice.call(grid.querySelectorAll('.ccCard'));
				var pending = cards.length;

				if (!pending) {
					return;
				}

				if (icon) {
					icon.classList.add('fa-spin');
				}

				cards.forEach(function(card) {
					var wasExpanded = card.classList.contains('ccCardExpanded');
					fetchCard(card.dataset.card, wasExpanded).then(function(html) {
						if (html && card.parentNode && window.CactiCards) {
							CactiCards.replaceCard(grid, adapter, card, html, wasExpanded);
						}
					}).always(function() {
						pending--;
						if (pending <= 0 && icon) {
							icon.classList.remove('fa-spin');
						}
					});
				});
			});
		}
	});
}

/* Lets the Node regression tests under tests/js load the guard and the Site filter rules. */
if (typeof module !== 'undefined' && module.exports) {
	module.exports = {
		mikrotikDashGuardPageTimer: mikrotikDashGuardPageTimer,
		mikrotikDashSiteValue: mikrotikDashSiteValue,
		mikrotikDashSiteExclusive: mikrotikDashSiteExclusive
	};
}
