export type LogStatus =
  | 'sent'
  | 'delivered'
  | 'read'
  | 'failed'
  | 'pending'
  | string;

export type LogStatusFilter =
  | ''
  | 'sent'
  | 'delivered'
  | 'read'
  | 'failed'
  | 'pending';

export type LogItem = {
  id: number;
  receiver: string;
  gateway: string;
  status: LogStatus;
  notification_id: string;
  notification_group: string;
  type_label: string;
  message: string;
  response: string;
  reference_id: string;
  created_at: string;
  created_at_formatted: string;
  updated_at: string;
  channel: string;
  channel_label: string;
};

export type LogChannel = {
  value: string;
  label: string;
  /** Whether this channel reports Delivered and Read. */
  reports_delivery: boolean;
};

export type LogsResponse = {
  items: LogItem[];
  total: number;
  per_page: number;
  current_page: number;
  total_pages: number;
  channels: LogChannel[];
};

export type LogsFilters = {
  page: number;
  per_page: number;
  status: LogStatusFilter;
  channel: string;
  type: string;
  search: string;
};
