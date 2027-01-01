<div>
    <x-panel.table-section :heading="__('Historie notifikací')" :description="__('Co panel poslal, komu, proč a jak to dopadlo, za posledních 90 dní. „Nikomu“ znamená, že událost neposílá žádný kanál.')">
        {{ $this->table }}
    </x-panel.table-section>
</div>
