import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { InstitutionTypeOption } from "@/types";
import { Head, router } from "@inertiajs/react";
import UniversityFormDialog from "./Partials/UniversityFormDialog";

/**
 * Standalone create route. Reuses the index dialog so the route stays functional.
 */
export default function Create({
    institutionTypes,
}: {
    institutionTypes: InstitutionTypeOption[];
}) {
    const backToIndex = () => router.visit(route("admin.universities.index"));

    return (
        <AuthenticatedLayout
            header={
                <h1 className="text-[28px] font-extrabold tracking-tight text-on-surface">
                    Tambah Institusi Pendidikan
                </h1>
            }
        >
            <Head title="Tambah Institusi Pendidikan" />

            <UniversityFormDialog
                institutionTypes={institutionTypes}
                open
                onOpenChange={(value) => {
                    if (!value) {
                        backToIndex();
                    }
                }}
            />
        </AuthenticatedLayout>
    );
}
