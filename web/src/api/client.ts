import type {
  ApplyResponse,
  ImportApi,
  PreviewResponse,
  RowsResponse,
  RowQuery,
  UploadOptions,
} from './types';

/**
 * The stable machine-readable envelope every HTTP error uses.
 */
export class ApiError extends Error {
  public readonly status: number;

  public readonly code: string;

  public constructor(status: number, code: string, message: string) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.code = code;
  }
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null;
}

function decode(body: string): unknown {
  try {
    return JSON.parse(body) as unknown;
  } catch {
    return null;
  }
}

function problem(status: number, body: string): ApiError {
  const parsed = decode(body);

  if (
    isRecord(parsed) &&
    typeof parsed.code === 'string' &&
    typeof parsed.detail === 'string'
  ) {
    return new ApiError(status, parsed.code, parsed.detail);
  }

  return new ApiError(
    status,
    'unexpected_response',
    status === 0
      ? 'The server could not be reached.'
      : `The server returned an unexpected ${String(status)} response.`,
  );
}

function upload(file: File, options: UploadOptions): Promise<PreviewResponse> {
  return new Promise((resolve, reject) => {
    const request = new XMLHttpRequest();
    request.open('POST', '/api/previews');
    request.responseType = 'text';

    request.upload.addEventListener('progress', (event) => {
      if (event.lengthComputable && event.total > 0) {
        options.onProgress?.(
          Math.min(100, Math.round((event.loaded / event.total) * 100)),
        );
      }
    });

    request.addEventListener('load', () => {
      const parsed = decode(request.responseText);

      if (request.status >= 200 && request.status < 300 && isRecord(parsed)) {
        resolve(parsed as unknown as PreviewResponse);

        return;
      }

      reject(problem(request.status, request.responseText));
    });

    request.addEventListener('error', () => {
      reject(
        new ApiError(
          0,
          'network_error',
          'The server could not be reached. Check that the API is running.',
        ),
      );
    });

    request.addEventListener('abort', () => {
      reject(new ApiError(0, 'aborted', 'The upload was cancelled.'));
    });

    options.signal?.addEventListener(
      'abort',
      () => {
        request.abort();
      },
      { once: true },
    );

    const body = new FormData();
    body.append('file', file);
    request.send(body);
  });
}

async function requestJson<T>(
  path: string,
  init?: RequestInit,
): Promise<T> {
  const response = await fetch(path, init);
  const body = await response.text();

  if (!response.ok) {
    throw problem(response.status, body);
  }

  return decode(body) as T;
}

function queryString(query: RowQuery): string {
  const parameters = new URLSearchParams();

  for (const [key, value] of Object.entries(query)) {
    if (value !== undefined && value !== '') {
      parameters.set(key, String(value));
    }
  }

  const encoded = parameters.toString();

  return encoded === '' ? '' : `?${encoded}`;
}

export const httpApi: ImportApi = {
  createPreview(file, options = {}) {
    return upload(file, options);
  },

  rows(id, query, signal) {
    return requestJson<RowsResponse>(
      `/api/previews/${encodeURIComponent(id)}/rows${queryString(query)}`,
      { signal, headers: { Accept: 'application/json' } },
    );
  },

  apply(id, signal) {
    return requestJson<ApplyResponse>(
      `/api/previews/${encodeURIComponent(id)}/apply`,
      {
        method: 'POST',
        signal,
        headers: { Accept: 'application/json' },
      },
    );
  },

  rejectsUrl(id) {
    return `/api/previews/${encodeURIComponent(id)}/rejects.csv`;
  },
};
