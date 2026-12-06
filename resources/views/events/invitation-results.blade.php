@if (session('invitation_results'))
    <section id="invitation-results" class="module-card mb-4" aria-labelledby="invitation-results-heading">
        <h2 id="invitation-results-heading" class="h4">Invitation results</h2>
        <div class="table-responsive">
            <table class="table mb-0">
                <thead>
                    <tr><th scope="col">Email address</th><th scope="col">Result</th></tr>
                </thead>
                <tbody>
                    @foreach (session('invitation_results') as $result)
                        <tr>
                            <td class="text-break">{{ $result['email'] }}</td>
                            <td>{{ $result['status'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endif
