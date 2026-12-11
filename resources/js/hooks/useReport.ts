import { useQuery } from '@tanstack/react-query';
import { fetchReport } from '../api/report';

const REFRESH_MS = 60_000;

/** The report, refetched every minute; the server cache keeps this cheap (KTD9). */
export function useReport() {
    return useQuery({
        queryKey: ['report'],
        queryFn: ({ signal }) => fetchReport(signal),
        refetchInterval: REFRESH_MS,
        staleTime: REFRESH_MS / 2,
    });
}
