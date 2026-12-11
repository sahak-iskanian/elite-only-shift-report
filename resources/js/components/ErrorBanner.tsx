interface Props {
    hasData: boolean;
    retrying: boolean;
    onRetry: () => void;
}

export default function ErrorBanner({ hasData, retrying, onRetry }: Props) {
    return (
        <div role="alert" className="flex items-center justify-between gap-4 rounded-md bg-red-50 px-4 py-3 text-sm text-red-800">
            <span>{hasData ? 'Could not refresh the report. Showing the last good data.' : 'Could not load the report.'}</span>
            <button
                type="button"
                onClick={onRetry}
                disabled={retrying}
                className="rounded-md bg-red-600 px-3 py-1 font-medium text-white disabled:opacity-50"
            >
                Retry
            </button>
        </div>
    );
}
