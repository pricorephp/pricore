import { Button } from '@/components/ui/button';

interface RateLimitMessageProps {
    message: string;
    onRetry: () => void;
}

export default function RateLimitMessage({
    message,
    onRetry,
}: RateLimitMessageProps) {
    return (
        <div role="alert" className="flex flex-col items-center gap-3">
            <span>{message}</span>
            <Button type="button" variant="outline" size="sm" onClick={onRetry}>
                Try again
            </Button>
        </div>
    );
}
