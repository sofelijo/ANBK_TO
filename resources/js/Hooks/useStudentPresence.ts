import { startStudentPresence } from '@/Lib/StudentPresence';
import { usePage } from '@inertiajs/react';
import { useEffect } from 'react';

export default function useStudentPresence(attemptId?: string, enabled = true) {
    const user = usePage().props.auth?.user;
    useEffect(() => {
        if (!enabled || user?.role !== 'student') return;
        return startStudentPresence(attemptId);
    }, [user?.id, user?.role, attemptId, enabled]);
}
