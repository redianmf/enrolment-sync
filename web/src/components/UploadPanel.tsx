import { useId, useState } from 'react';
import { ApiError } from '../api/client';
import type { ImportApi, PreviewResponse } from '../api/types';

interface UploadPanelProps {
  api: ImportApi;
  onUploaded: (preview: PreviewResponse) => void;
  notice?: string | null;
}

function messageFor(error: unknown): string {
  if (error instanceof ApiError) {
    return error.message;
  }

  if (error instanceof Error) {
    return error.message;
  }

  return 'The upload failed for an unknown reason.';
}

export function UploadPanel({ api, onUploaded, notice }: UploadPanelProps) {
  const inputId = useId();
  const [file, setFile] = useState<File | null>(null);
  const [uploading, setUploading] = useState(false);
  const [progress, setProgress] = useState(0);
  const [error, setError] = useState<string | null>(null);

  function choose(next: File | null) {
    setError(null);

    if (next !== null && !next.name.toLowerCase().endsWith('.csv')) {
      setFile(null);
      setError('Choose a .csv file exported from the student system.');

      return;
    }

    setFile(next);
  }

  async function submit() {
    if (file === null || uploading) {
      return;
    }

    setUploading(true);
    setProgress(0);
    setError(null);

    try {
      const preview = await api.createPreview(file, {
        onProgress: setProgress,
      });
      onUploaded(preview);
    } catch (problem) {
      setError(messageFor(problem));
    } finally {
      setUploading(false);
    }
  }

  return (
    <section aria-labelledby="upload-heading" className="panel upload-panel">
      <div className="section-heading">
        <p className="eyebrow">Step 1</p>
        <h2 id="upload-heading">Upload an enrolment export</h2>
        <p>
          Nothing is written yet. The file is classified first, so every row can
          be explained before an apply.
        </p>
      </div>

      {notice !== null && notice !== undefined ? (
        <p className="notice" role="status">
          {notice}
        </p>
      ) : null}

      <label className="dropzone" htmlFor={inputId}>
        <span className="dropzone__title">Choose a CSV file</span>
        <span className="dropzone__hint">
          Header row required. The file must be UTF-8 and at most 64 MB.
        </span>
        <input
          accept=".csv,text/csv"
          id={inputId}
          onChange={(event) => {
            choose(event.target.files?.[0] ?? null);
          }}
          type="file"
        />
      </label>

      {file !== null ? (
        <p className="file-summary">
          <strong>{file.name}</strong>
          <span>{(file.size / 1_048_576).toFixed(2)} MB</span>
        </p>
      ) : null}

      {uploading ? (
        <div className="progress" role="status">
          <progress aria-label="Upload progress" max={100} value={progress} />
          <span>{progress}% uploaded</span>
        </div>
      ) : null}

      {error !== null ? (
        <p className="error" role="alert">
          {error}
        </p>
      ) : null}

      <button
        className="button button--primary"
        disabled={file === null || uploading}
        onClick={() => {
          void submit();
        }}
        type="button"
      >
        {uploading ? 'Building preview…' : 'Preview file'}
      </button>
    </section>
  );
}
