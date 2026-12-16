<x-mcp::app :title="$title">
    <x-slot:head>
        <style>
            /*
             * Theme: the laravel/mcp SDK sets data-theme and color-scheme on <html> and writes the
             * host's style variables (--color-*, --font-*) inline on :root, which overrides the
             * defaults below. light-dark() follows color-scheme, so the fallbacks fit both themes.
             */
            :root {
                color-scheme: light dark;
                --color-background-primary: light-dark(#ffffff, #1f1f1e);
                --color-background-secondary: light-dark(#f6f6f5, #2a2a28);
                --color-text-primary: light-dark(#1f1f1e, #f4f4f2);
                --color-text-secondary: light-dark(#5f5f5b, #a9a9a4);
                --color-text-danger: light-dark(#b42318, #f97066);
                --color-border-primary: light-dark(#e4e4e1, #3a3a37);
                --font-sans: system-ui, -apple-system, "Segoe UI", sans-serif;
                --font-text-sm-size: 13px;
                --border-radius-md: 8px;
            }

            * { box-sizing: border-box; }

            body {
                margin: 0;
                padding: 12px;
                font-family: var(--font-sans);
                font-size: var(--font-text-sm-size);
                line-height: 1.45;
                color: var(--color-text-primary);
                background: var(--color-background-primary);
            }

            .summary { margin: 0; font-weight: 600; }
            .filters { margin: 2px 0 10px; color: var(--color-text-secondary); overflow-wrap: anywhere; }
            .message { margin: 0; color: var(--color-text-secondary); overflow-wrap: anywhere; }
            .message.error { color: var(--color-text-danger); white-space: pre-wrap; }

            /* Grows with its rows up to a limit, then scrolls in both directions with a sticky header. */
            .scroll {
                max-height: 420px;
                overflow: auto;
                border: 1px solid var(--color-border-primary);
                border-radius: var(--border-radius-md);
            }

            /* separate + zero spacing: with collapse the header's bottom line stays behind when it sticks. */
            table { width: 100%; border-collapse: separate; border-spacing: 0; }

            th, td {
                padding: 7px 12px;
                text-align: left;
                white-space: nowrap;
                border-bottom: 1px solid var(--color-border-primary);
            }

            tbody tr:last-child td { border-bottom: 0; }

            th {
                position: sticky;
                top: 0;
                z-index: 1;
                font-weight: 600;
                color: var(--color-text-secondary);
                background: var(--color-background-secondary);
            }

            .amount { text-align: right; font-variant-numeric: tabular-nums; }
            td.date, td.number { font-variant-numeric: tabular-nums; }

            /* Narrow: tighter cells and the date may wrap after the comma, so the total stays in view.
               Anything still too wide scrolls inside .scroll instead of being cut off. */
            @media (max-width: 480px) {
                body { padding: 8px; font-size: 12px; }
                th, td { padding: 5px 6px; }
                td.date { white-space: normal; min-width: 6.5em; }
            }
        </style>

        <script type="module">
        // Pure functions below, up to the closing marker, are run by tests/Feature/Mcp/OrdersTableAppTest.php through Node.
        // <orders-table-logic>
        const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

        function formatMoney(cents, currency) {
            const whole = Math.trunc(cents / 100);
            const minor = String(cents % 100).padStart(2, '0');

            return `${whole}.${minor} ${currency}`;
        }

        // "14 Dec 2026, 19:59", always UTC, whatever the viewer's time zone or locale.
        function formatDate(iso) {
            const date = new Date(iso);

            if (Number.isNaN(date.getTime())) {
                return String(iso);
            }

            const pad = (number) => String(number).padStart(2, '0');

            return `${date.getUTCDate()} ${MONTHS[date.getUTCMonth()]} ${date.getUTCFullYear()}, `
                + `${pad(date.getUTCHours())}:${pad(date.getUTCMinutes())}`;
        }

        function describeFilters(filters) {
            const statuses = Array.isArray(filters?.status) && filters.status.length > 0
                ? filters.status.join(', ')
                : 'all';
            const from = filters?.date_from;
            const to = filters?.date_to;
            const dates = from && to ? `${from} to ${to}` : from ? `from ${from}` : to ? `until ${to}` : 'any';

            return `Status: ${statuses} · Created (UTC): ${dates} · Limit: ${filters?.limit ?? '-'}`;
        }

        // "oldest first" for sort=oldest; "newest first", the tool's default, for anything else or no sort.
        function sortLabel(sort) {
            return sort === 'oldest' ? 'oldest first' : 'newest first';
        }

        // What to show when the client cancels the list-orders call.
        function cancelledView(params) {
            const reason = typeof params?.reason === 'string' && params.reason.trim() !== '' ? ` (${params.reason.trim()})` : '';

            return { kind: 'notice', message: `The list-orders call was cancelled${reason}. Ask again to see the orders.` };
        }

        // What to show when the page cannot connect to the client, so it never waits forever.
        function connectionFailedView(error) {
            return { kind: 'error', message: `Error: the table could not connect to the client${errorDetail(error)} The text answer above is still complete.` };
        }

        // What to show when the page itself fails to show a result (a bug here, not a connection problem).
        function renderFailedView(error) {
            return { kind: 'error', message: `Error: the table could not show the list-orders result${errorDetail(error)} The text answer above is still complete.` };
        }

        // ": detail." or "." for the end of an error sentence.
        function errorDetail(error) {
            const message = typeof error?.message === 'string' ? error.message.trim().replace(/\.+$/, '') : '';

            return message === '' ? '.' : `: ${message}.`;
        }

        // Shows one result; if building or showing it throws, shows that failure instead of passing it on.
        function renderWith(showView, result) {
            try {
                showView(viewModel(result));
            } catch (error) {
                showView(renderFailedView(error));
            }
        }

        // What to show for one list-orders result. An error, or a result without order data,
        // shows the tool's own text, never "No orders found".
        function viewModel(result) {
            const data = result?.structuredContent;

            if (result?.isError || !data || !Array.isArray(data.orders)) {
                const text = (result?.content ?? []).map((item) => item?.text ?? '').join('\n').trim();

                return { kind: 'error', message: `Error: ${text || 'list-orders returned no order data.'}` };
            }

            const filters = describeFilters(data.filters);

            if (data.orders.length === 0) {
                return { kind: 'empty', message: 'No orders found.', filters };
            }

            return {
                kind: 'rows',
                summary: `Showing ${data.returned} of ${data.total_matching} orders, ${sortLabel(data.filters?.sort)}`,
                filters,
                rows: data.orders.map((order) => [
                    String(order.number),
                    String(order.status),
                    formatDate(order.created_at),
                    formatMoney(order.total_cents, order.currency),
                ]),
            };
        }
        // </orders-table-logic>

        // Values go into the page with textContent only, never as HTML markup.
        const COLUMN_CLASSES = ['number', 'status', 'date', 'amount'];

        // How long the client may take to answer ui/initialize before the page says it could not connect.
        const CONNECT_TIMEOUT_MS = 10000;

        function render(result) {
            renderWith(show, result);
        }

        function show(view) {
            const summary = document.getElementById('summary');
            const filters = document.getElementById('filters');
            const message = document.getElementById('message');
            const scroll = document.getElementById('scroll');

            summary.hidden = view.kind !== 'rows';
            filters.hidden = !view.filters;
            message.hidden = view.kind === 'rows';
            scroll.hidden = view.kind !== 'rows';

            message.className = view.kind === 'error' ? 'message error' : 'message';
            message.setAttribute('role', view.kind === 'error' ? 'alert' : 'status');
            message.textContent = view.message ?? '';
            filters.textContent = view.filters ?? '';
            summary.textContent = view.summary ?? '';

            const body = document.querySelector('#orders tbody');
            body.replaceChildren();

            for (const cells of view.rows ?? []) {
                const row = body.insertRow();

                cells.forEach((value, index) => {
                    const cell = row.insertCell();
                    cell.className = COLUMN_CLASSES[index];
                    cell.textContent = value;
                });
            }
        }

        let connected = false;
        let timedOut = false;

        const connectTimer = setTimeout(() => {
            if (!connected) {
                timedOut = true;
                show(connectionFailedView(new Error('no answer within 10 seconds')));
            }
        }, CONNECT_TIMEOUT_MS);

        createMcpApp(async (app) => {
            connected = true;
            clearTimeout(connectTimer);

            // A slow client answered after all: take back the connection error until the result comes.
            if (timedOut) {
                show({ kind: 'notice', message: 'Waiting for list-orders…' });
            }

            // Cancellation and resizing first: onToolResult runs queued results at once.
            app.onToolCancelled((params) => show(cancelledView(params)));
            app.autoResize();
            app.onToolResult(render);
        }).catch((error) => {
            clearTimeout(connectTimer);
            show(connectionFailedView(error));
        });
        </script>
    </x-slot:head>

    <p id="summary" class="summary" hidden></p>
    <p id="filters" class="filters" hidden></p>
    <p id="message" class="message" role="status">Waiting for list-orders…</p>

    <div id="scroll" class="scroll" hidden>
        <table id="orders">
            <thead>
                <tr>
                    <th scope="col">Number</th>
                    <th scope="col">Status</th>
                    <th scope="col">Created (UTC)</th>
                    <th scope="col" class="amount">Total</th>
                </tr>
            </thead>
            <tbody></tbody>
        </table>
    </div>
</x-mcp::app>
