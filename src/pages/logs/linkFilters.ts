import type { LogChannel, LogStatusFilter } from './types';

export type LinkFilters = {
  status: LogStatusFilter;
  channel: string;
};

const BASE_STATUSES: LogStatusFilter[] = ['sent', 'failed', 'pending'];
const DELIVERY_STATUSES: LogStatusFilter[] = ['delivered', 'read'];

/**
 * Reads the filters a link into the Logs page asks for, such as
 * `#/logs?status=failed&channel=whatsapp`.
 *
 * Only values the page can show are kept: a status must be one of the page's
 * tabs, and a channel must be registered while the channel filter is visible
 * (two or more channels). Anything else is ignored, so a link without
 * parameters, or with unknown ones, opens the page exactly as before.
 *
 * @since TEXTY_VERSION
 */
export const linkFilters = (
  params: URLSearchParams,
  channels: LogChannel[]
): LinkFilters => {
  const showChannels: boolean = channels.length > 1;
  const reportsDelivery: boolean = channels.some(
    (c: LogChannel) => c.reports_delivery
  );

  const allowedStatuses: LogStatusFilter[] = reportsDelivery
    ? [...BASE_STATUSES, ...DELIVERY_STATUSES]
    : BASE_STATUSES;

  const askedStatus: string = params.get('status') ?? '';
  const askedChannel: string = params.get('channel') ?? '';

  const status: LogStatusFilter = allowedStatuses.includes(
    askedStatus as LogStatusFilter
  )
    ? (askedStatus as LogStatusFilter)
    : '';

  const channel: string =
    showChannels && channels.some((c: LogChannel) => c.value === askedChannel)
      ? askedChannel
      : '';

  return { status, channel };
};
