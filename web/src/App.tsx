import { useCallback, useState } from 'react';
import { httpApi } from './api/client';
import type { ImportApi, PreviewResponse } from './api/types';
import { PreviewPanel } from './components/PreviewPanel';
import { UploadPanel } from './components/UploadPanel';

interface AppProps {
  api?: ImportApi;
}

export function App({ api = httpApi }: AppProps) {
  const [session, setSession] = useState<PreviewResponse | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  const handleUploaded = useCallback((preview: PreviewResponse) => {
    setNotice(null);
    setSession(preview);
  }, []);

  const handleExpired = useCallback(() => {
    setSession(null);
    setNotice(
      'That preview expired or was removed. Upload the file again to build a fresh preview.',
    );
  }, []);

  const handleReset = useCallback(() => {
    setSession(null);
    setNotice(null);
  }, []);

  return (
    <div className="app">
      <header className="masthead">
        <div>
          <p className="eyebrow">Enrolment Sync</p>
          <h1>See every change before it is written.</h1>
          <p className="lede">
            Upload a SIS export, inspect the classification of every row, then
            apply it. The file is the source of truth; newer stored data is never
            overwritten.
          </p>
        </div>
        <ol className="steps" aria-label="Import steps">
          <li>Upload</li>
          <li>Preview</li>
          <li>Apply</li>
        </ol>
      </header>

      <main>
        {session === null ? (
          <UploadPanel
            api={api}
            notice={notice}
            onUploaded={handleUploaded}
          />
        ) : (
          <PreviewPanel
            api={api}
            onExpired={handleExpired}
            onReset={handleReset}
            session={session}
          />
        )}
      </main>
    </div>
  );
}
