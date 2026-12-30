import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import ThemeSettingsPanel from './theme-settings';

export default function ThemeDialog({
    open,
    onOpenChange,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="ts-scroll max-h-[85vh] overflow-y-auto border-ts-hairline bg-ts-toolbar text-ts-text sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle className="text-sm">Appearance</DialogTitle>
                    <DialogDescription className="text-xs text-ts-text-muted">
                        Changes apply at once.
                    </DialogDescription>
                </DialogHeader>
                <ThemeSettingsPanel />
            </DialogContent>
        </Dialog>
    );
}
