export type Action = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict';

export type Reason =
  | 'ok'
  | 'invalid_email'
  | 'missing_field'
  | 'bad_date'
  | 'ends_before_start'
  | 'role_conflict_in_file'
  | 'stale_source'
  | 'duplicate_in_file';

export interface ActionCounts {
  create: number;
  update: number;
  unchanged: number;
  skip: number;
  conflict: number;
}

export interface PreviewSummary {
  rows: number;
  actions: ActionCounts;
  rejected: number;
  warnings: number;
  deleted: number;
}

export interface PreviewResponse {
  preview_id: string;
  filename: string;
  summary: PreviewSummary;
  expires_at: string;
}

export interface PreviewRow {
  line: number;
  action: Action;
  reason: Reason;
  detail: string;
  warning: string | null;
  email: string;
  course_code: string;
  values: Record<string, string>;
}

export interface RowsResponse {
  preview_id: string;
  page: number;
  per_page: number;
  total: number;
  total_pages: number;
  rows: PreviewRow[];
}

export interface ApplyResponse {
  preview_id: string;
  summary: PreviewSummary;
  written: number;
}

export interface RowQuery {
  action?: string;
  reason?: string;
  q?: string;
  page?: number;
  per_page?: number;
}

export interface UploadOptions {
  onProgress?: (percent: number) => void;
  signal?: AbortSignal;
}

export interface ImportApi {
  createPreview(file: File, options?: UploadOptions): Promise<PreviewResponse>;
  rows(
    id: string,
    query: RowQuery,
    signal?: AbortSignal,
  ): Promise<RowsResponse>;
  apply(id: string, signal?: AbortSignal): Promise<ApplyResponse>;
  rejectsUrl(id: string): string;
}
