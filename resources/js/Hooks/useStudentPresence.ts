import { usePage } from '@inertiajs/react';
import { useEffect } from 'react';

export default function useStudentPresence(attemptId?: string, enabled = true) {
    const user = usePage().props.auth?.user;
    useEffect(() => {
        if (!enabled || user?.role !== 'student') return;
        let pending = false;
        let stopped = false;
        const heartbeat = async () => {
            if (pending || stopped || document.visibilityState !== 'visible') return;
            pending = true;
            try {
                await window.axios.post(route('student.presence'), { attempt_id: attemptId ?? null }, { timeout: 10000 });
            } catch (error) {
                const status = (error as { response?: { status?: number } }).response?.status;
                if (status === 401 || status === 403 || status === 419) stopped = true;
            } finally { pending = false; }
        };
        void heartbeat();
        const timer = window.setInterval(() => void heartbeat(), 30000);
        const onVisibility = () => { void heartbeat(); };
        document.addEventListener('visibilitychange', onVisibility);
        return () => {
            stopped = true;
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', onVisibility);
        };
    }, [user?.id, user?.role, attemptId, enabled]);
}
