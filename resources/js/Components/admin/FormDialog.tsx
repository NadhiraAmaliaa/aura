import { Button } from "@/Components/ui/button";
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from "@/Components/ui/dialog";
import { FormEventHandler, ReactNode } from "react";

export default function FormDialog({
    open,
    onOpenChange,
    title,
    description,
    onSubmit,
    processing = false,
    submitLabel = "Simpan",
    contentClassName = "sm:max-w-lg",
    fitViewport = false,
    children,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    description?: ReactNode;
    onSubmit: FormEventHandler;
    processing?: boolean;
    submitLabel?: string;
    contentClassName?: string;
    /**
     * Never taller than the viewport: the title, the close button and the
     * actions stay put and only the fields between them scroll, when they
     * must (as in the Izin Datang Terlambat details). Off by default.
     */
    fitViewport?: boolean;
    children: ReactNode;
}) {
    const footer = (
        <DialogFooter className={fitViewport ? "mt-4 gap-2 pt-2" : "gap-2 pt-2"}>
            <Button
                type="button"
                variant="outline"
                onClick={() => onOpenChange(false)}
            >
                Batal
            </Button>
            <Button type="submit" disabled={processing}>
                {submitLabel}
            </Button>
        </DialogFooter>
    );

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                className={
                    fitViewport
                        ? `max-h-[calc(100dvh-2rem)] grid-rows-[auto_minmax(0,1fr)] ${contentClassName}`
                        : contentClassName
                }
            >
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    {description && (
                        <DialogDescription>{description}</DialogDescription>
                    )}
                </DialogHeader>
                {fitViewport ? (
                    <form
                        onSubmit={onSubmit}
                        className="grid min-h-0 grid-rows-[minmax(0,1fr)_auto]"
                    >
                        <div className="-mx-6 min-h-0 space-y-5 overflow-y-auto px-6 pb-1">
                            {children}
                        </div>
                        {footer}
                    </form>
                ) : (
                    <form onSubmit={onSubmit} className="space-y-5">
                        {children}
                        {footer}
                    </form>
                )}
            </DialogContent>
        </Dialog>
    );
}
