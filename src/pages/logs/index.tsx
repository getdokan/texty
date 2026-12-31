import {
  Button,
  DataViews,
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  type DataViewField,
  type DataViewState,
} from '@wedevs/plugin-ui';
import { __ } from '@wordpress/i18n';
import { Download } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { useSearchParams } from 'react-router-dom';

import LogDetailDialog from './components/LogDetailDialog';
import PendingActions from './components/PendingActions';
import StatusBadge from './components/StatusBadge';
import { useLogs } from './hooks/useLogs';
import { linkFilters } from './linkFilters';
import type {
  LogChannel,
  LogItem,
  LogsFilters,
  LogStatusFilter,
} from './types';

type LogsView = DataViewState & {
  search?: string;
  status?: LogStatusFilter;
};

// The Select needs a non-empty value for "All".
const ALL_CHANNELS = 'all';

const DEFAULT_VIEW: LogsView = {
  type: 'table',
  page: 1,
  perPage: 30,
  fields: ['created_at', 'type_label', 'status', 'details'],
  search: '',
  status: '',
  layout: {
    styles: {
      created_at: {
        width: '25%',
      },
      type_label: {
        width: '25%',
      },
      status: {
        width: '15%',
      },
      details: {
        width: '35%',
      },
    },
  },
};

// Used once an add-on registers a second channel: the Channel column joins
// the table and the other columns make room for it.
const CHANNEL_VIEW_FIELDS: string[] = [
  'created_at',
  'type_label',
  'channel',
  'status',
  'details',
];

const CHANNEL_VIEW_STYLES = {
  created_at: {
    width: '22%',
  },
  type_label: {
    width: '25%',
  },
  channel: {
    width: '11%',
  },
  status: {
    width: '12%',
  },
  details: {
    width: '30%',
  },
};

// Channels known at page load, so the first render already has the right
// columns. Lite alone registers only SMS.
const initialChannels = (): LogChannel[] =>
  Array.isArray(window.texty?.log_channels) ? window.texty.log_channels : [];

const Logs = () => {
  const [searchParams] = useSearchParams();
  // A link such as `#/logs?status=failed&channel=whatsapp` opens the page
  // already filtered. Without one, the page opens exactly as before.
  const [view, setView] = useState<LogsView>(() => ({
    ...DEFAULT_VIEW,
    status: linkFilters(searchParams, initialChannels()).status,
  }));
  const [activeLog, setActiveLog] = useState<LogItem | null>(null);
  const [detailOpen, setDetailOpen] = useState<boolean>(false);
  const [channel, setChannel] = useState<string>(
    () => linkFilters(searchParams, initialChannels()).channel
  );

  // Following another link while the page is open applies its filters too.
  const linkQuery: string = searchParams.toString();
  const firstQuery = useRef<string>(linkQuery);
  useEffect(() => {
    if (linkQuery === firstQuery.current) {
      return;
    }
    firstQuery.current = linkQuery;
    const next = linkFilters(
      new URLSearchParams(linkQuery),
      initialChannels()
    );
    setChannel(next.channel);
    setView((prev: LogsView) => ({ ...prev, status: next.status, page: 1 }));
  }, [linkQuery]);

  const filters: LogsFilters = useMemo(
    () => ({
      page: view.page ?? 1,
      per_page: view.perPage ?? 10,
      status: view.status ?? '',
      channel,
      type: '',
      search: view.search ?? '',
    }),
    [view.page, view.perPage, view.status, view.search, channel]
  );

  const { data, loading, refresh } = useLogs(filters);

  const channels: LogChannel[] =
    data.channels && data.channels.length > 0
      ? data.channels
      : initialChannels();

  // With SMS alone the screen stays as it was before channels existed.
  const showChannels: boolean = channels.length > 1;
  const showDeliveryTabs: boolean = channels.some(
    (c: LogChannel) => c.reports_delivery
  );

  const tableView: LogsView = useMemo(
    () =>
      showChannels
        ? ({
            ...view,
            fields: CHANNEL_VIEW_FIELDS,
            layout: { styles: CHANNEL_VIEW_STYLES },
          } as LogsView)
        : view,
    [view, showChannels]
  );

  const activeChannelLabel: string =
    channels.find((c: LogChannel) => c.value === channel)?.label ??
    __('All', 'texty');

  const handleChannelChange = (value: string | null): void => {
    const next: string = !value || value === ALL_CHANNELS ? '' : value;
    setChannel(next);
    // A new filter starts from the first page.
    setView((prev: LogsView) => ({ ...prev, page: 1 }));
  };

  const handleView = (log: LogItem): void => {
    setActiveLog(log);
    setDetailOpen(true);
  };

  const handleExport = (): void => {
    const params = new URLSearchParams();
    if (filters.status) {
      params.set('status', filters.status);
    }
    if (filters.channel) {
      params.set('channel', filters.channel);
    }
    if (filters.search) {
      params.set('search', filters.search);
    }

    // The export opens in a new tab (not through apiFetch), so REST cookie
    // auth needs the nonce on the query string.
    const nonce: string = window.texty?.nonce ?? '';
    if (nonce) {
      params.set('_wpnonce', nonce);
    }

    const restUrl: string =
      window.texty?.rest_url ?? `${window.location.origin}/wp-json/`;
    const url: string = `${restUrl}texty/v1/logs/export?${params.toString()}`;
    window.open(url, '_blank');
  };

  const fields: DataViewField<LogItem>[] = useMemo(
    () => [
      {
        id: 'created_at',
        label: __('Date & Time', 'texty'),
        render: ({ item }: { item: LogItem }) => (
          <span className="text-sm text-foreground">
            {item.created_at_formatted || item.created_at}
          </span>
        ),
        getValue: ({ item }: { item: LogItem }) => item.created_at,
      },
      {
        id: 'type_label',
        label: __('Type', 'texty'),
        render: ({ item }: { item: LogItem }) => (
          <span className="text-sm font-medium text-foreground">
            {item.type_label || '—'}
          </span>
        ),
        getValue: ({ item }: { item: LogItem }) =>
          item.type_label || item.notification_id,
      },
      {
        id: 'channel',
        label: __('Channel', 'texty'),
        render: ({ item }: { item: LogItem }) => (
          <span className="text-sm text-foreground">
            {item.channel_label || __('SMS', 'texty')}
          </span>
        ),
        getValue: ({ item }: { item: LogItem }) => item.channel || 'sms',
      },
      {
        id: 'status',
        label: __('Status', 'texty'),
        render: ({ item }: { item: LogItem }) => (
          <StatusBadge status={item.status} />
        ),
        getValue: ({ item }: { item: LogItem }) => item.status,
      },
      {
        id: 'details',
        label: __('Details', 'texty'),
        render: ({ item }: { item: LogItem }) => (
          <div className="flex items-center gap-4">
            <button
              type="button"
              onClick={() => handleView(item)}
              className="cursor-pointer bg-transparent p-0 text-sm font-medium text-foreground underline underline-offset-4 hover:text-primary"
            >
              {__('View Log', 'texty')}
            </button>
            {item.status === 'pending' && (
              <PendingActions logId={item.id} onDone={refresh} />
            )}
          </div>
        ),
        getValue: () => '',
      },
    ],
    [refresh]
  );

  const channelFilter = (
    <Select
      key="channel"
      value={channel || ALL_CHANNELS}
      onValueChange={handleChannelChange}
    >
      <SelectTrigger
        className="w-40 gap-2"
        aria-label={__('Channel', 'texty')}
      >
        <span>{activeChannelLabel}</span>
      </SelectTrigger>
      <SelectContent>
        <SelectItem value={ALL_CHANNELS}>
          {__('All', 'texty')}
        </SelectItem>
        {channels.map((c: LogChannel) => (
          <SelectItem key={c.value} value={c.value}>
            {c.label}
          </SelectItem>
        ))}
      </SelectContent>
    </Select>
  );

  const exportButton = (
    <Button
      key="export"
      variant="outline"
      size="sm"
      onClick={handleExport}
      className="gap-2"
    >
      <Download className="size-4" />
      {__('Export CSV', 'texty')}
    </Button>
  );

  return (
    <div className="flex flex-col gap-6">
      <DataViews<LogItem>
        // The status tabs only read their starting tab once, so a new link
        // into the page starts a fresh table.
        key={linkQuery}
        namespace="texty_logs"
        view={tableView}
        onChangeView={(next: DataViewState) => setView(next as LogsView)}
        fields={fields}
        data={data.items}
        getItemId={(item: LogItem) => String(item.id)}
        isLoading={loading}
        paginationInfo={{
          totalItems: data.total,
          totalPages: data.total_pages,
        }}
        search
        searchPlaceholder={__('Search logs', 'texty')}
        emptyTitle={__('No logs yet', 'texty')}
        emptyDescription={__(
          'SMS events will appear here as your gateway sends messages.',
          'texty'
        )}
        tabs={{
          viewKey: 'status',
          defaultValue: linkFilters(searchParams, channels).status,
          items: [
            { value: '', label: __('All', 'texty') },
            { value: 'sent', label: __('Sent', 'texty') },
            ...(showDeliveryTabs
              ? [
                  { value: 'delivered', label: __('Delivered', 'texty') },
                  { value: 'read', label: __('Read', 'texty') },
                ]
              : []),
            { value: 'failed', label: __('Failed', 'texty') },
            { value: 'pending', label: __('Pending', 'texty') },
          ],
          headerContent: showChannels
            ? [channelFilter, exportButton]
            : [exportButton],
        }}
      />

      <LogDetailDialog
        log={activeLog}
        open={detailOpen}
        onOpenChange={setDetailOpen}
      />
    </div>
  );
};

export default Logs;
