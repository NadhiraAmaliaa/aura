import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { InstitutionTypeOption, University } from "@/types";
import { Head, router } from "@inertiajs/react";
import UniversityFormDialog from "./Partials/UniversityFormDialog";

/**
 * Standalone edit route. Reuses the index dialog so the route stays functional.
 */
export default function Edit({
    university,
    institutionTypes,
}: {
    university: University;
    institutionTypes: InstitutionTypeOption[];
}) {
    const backToIndex = () => router.visit(route("admin.universities.index"));

    return (
        <AuthenticatedLayout
            header={
                <h1 className="text-[28px] font-extrabold tracking-tight text-on-surface">
                    Ubah Institusi Pendidikan
                </h1>
            }
        >
            <Head title="Ubah Institusi Pendidikan" />

            <UniversityFormDialog
                institutionTypes={institutionTypes}
                university={university}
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
